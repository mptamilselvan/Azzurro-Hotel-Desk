<?php

namespace App\Services\Hotel;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

class HotelRunner
{
    private HotelClock $clock;

    private StaffScheduler $cleaners;

    private StaffScheduler $repairers;

    private int|string $eventCursor = 0;

    /** @var array<string, array<string, mixed>> */
    private array $bookings = [];

    /** @var array<string, string> booking_id => room */
    private array $assignments = [];

    /** @var array<string, true> */
    private array $reservedRooms = [];

    /** @var array<string, true> rooms blocked by notices/repairs */
    private array $blockedRooms = [];

    /** @var array<string, array{room: string, dirty_at: CarbonImmutable, deadline: CarbonImmutable}> */
    private array $pendingCleans = [];

    /** @var array<string, true> rooms currently being cleaned */
    private array $cleaningInProgress = [];

    /** @var array<string, array{room: string, reported_at: CarbonImmutable, deadline: CarbonImmutable}> */
    private array $pendingRepairs = [];

    /** @var array<string, true> */
    private array $repairInProgress = [];

    /** @var array<string, array{message_id: string, booking_id: ?string, text: string, received_at: CarbonImmutable, urgent: bool, deadline: CarbonImmutable}> */
    private array $pendingMessages = [];

    /** @var array<string, true> */
    private array $repliedMessages = [];

    /** @var list<array<string, mixed>> */
    private array $notices = [];

    /** @var array<string, CarbonImmutable> booking_id => arrived_at */
    private array $waitingArrivals = [];

    /**
     * Local requirement overrides that must survive stale /bookings snapshots.
     *
     * @var array<string, array{room_type?: string, step_free?: bool, comment?: string}>
     */
    private array $requirementOverrides = [];

    private bool $dayRunning = true;

    private int $actionsTaken = 0;

    /** @var callable|null */
    private $logger;

    public function __construct(
        private readonly HotelApiClient $api,
        private readonly RoomAssigner $assigner,
        private readonly MessageResponder $messages,
        private readonly NoticeHandler $noticesHandler,
    ) {
        $this->clock = new HotelClock;
        $this->cleaners = new StaffScheduler($this->clock, (int) config('hotel.cleaners', 2));
        $this->repairers = new StaffScheduler($this->clock, (int) config('hotel.repairers', 1));
    }

    public function setLogger(callable $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Run until the hotel day ends or $maxSeconds elapses.
     */
    public function run(?int $maxSeconds = null): int
    {
        $started = time();
        $poll = (float) config('hotel.poll_seconds', 2);
        $idleRounds = 0;

        $this->log('Hotel manager starting. Waiting for a running day…');

        while ($this->dayRunning) {
            if ($maxSeconds !== null && (time() - $started) >= $maxSeconds) {
                $this->log('Stopping after max runtime.');
                break;
            }

            try {
                $hadWork = $this->tick();
                $idleRounds = $hadWork ? 0 : $idleRounds + 1;
            } catch (Throwable $e) {
                $message = $e->getMessage();
                if (str_contains(strtolower($message), 'no hotel day')) {
                    $this->log('No hotel day running yet: '.$message);
                    sleep(max(1, (int) ceil($poll)));
                    continue;
                }

                $this->log('Tick error: '.$message);
                Log::error('Hotel tick failed', ['exception' => $e]);
                usleep((int) ($poll * 1_000_000));
                continue;
            }

            // Official hotel day is 06:00–22:00.
            if ($this->clock->hasTime() && $this->pastDayEnd()) {
                $this->log('Hotel day ended at '.$this->clock->now()->format('H:i').'.');
                break;
            }

            // Heuristic end: long idle after we have seen events.
            if ($idleRounds > 90 && $this->actionsTaken > 0) {
                $this->log('No new events for a while; assuming day finished.');
                break;
            }

            usleep((int) max(200_000, $poll * 1_000_000));
        }

        $this->log("Done. Actions taken: {$this->actionsTaken}");

        return $this->actionsTaken;
    }

    public function tick(): bool
    {
        $hadWork = false;

        $eventPayload = $this->api->events($this->eventCursor);
        $events = $eventPayload['events'] ?? [];
        $next = $eventPayload['next'] ?? null;

        foreach ($events as $event) {
            $hadWork = true;
            $this->handleEvent($event);
        }

        // API contract: reuse the `next` cursor from the last answer as `after`.
        if ($next !== null && $next !== '') {
            $this->eventCursor = $next;
        } elseif ($events !== []) {
            $last = end($events);
            if (is_array($last) && isset($last['event_id'])) {
                $this->eventCursor = $last['event_id'];
            }
        }

        $this->refreshSnapshot();
        // Notices first so deadline cleans start before new assignments consume free rooms.
        $this->processNotices();
        $this->dispatchCleaning();
        $this->dispatchRepairs();
        $this->processArrivals();
        $this->processPendingAssignments();
        $this->processMessages();
        // Second clean pass after checkouts / reclaim freed rooms.
        $this->dispatchCleaning();

        return $hadWork;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function handleEvent(array $event): void
    {
        $type = (string) ($event['type'] ?? '');
        $data = $this->eventData($event);
        $when = $event['occurred_at'] ?? $data['occurred_at'] ?? null;
        $this->clock->advanceTo(is_string($when) || is_numeric($when) ? $when : null);

        $this->log("Event {$type} @ ".$this->clock->now()->format('H:i').' '.json_encode($data));

        match ($type) {
            'booking.created' => $this->onBookingCreated($data),
            'booking.changed' => $this->onBookingChanged($data),
            'booking.cancelled' => $this->onBookingCancelled($data),
            'guest.arrived' => $this->onGuestArrived($data),
            'guest.checked_out' => $this->onGuestCheckedOut($data),
            'message.received' => $this->onMessageReceived($data, $when),
            'cleaning.finished' => $this->onCleaningFinished($data),
            'repair.finished' => $this->onRepairFinished($data),
            'notice' => $this->onNotice($data, $when),
            default => null,
        };
    }

    /**
     * Flatten event payloads whether fields are nested under data or top-level.
     *
     * Important: do NOT drop a booking's `type` field (room type). Only strip the
     * event envelope keys like "booking.created".
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function eventData(array $event): array
    {
        $nested = is_array($event['data'] ?? null) ? $event['data'] : [];
        if ($nested !== []) {
            return $nested;
        }

        $flat = $event;
        unset($flat['data'], $flat['event_id'], $flat['occurred_at']);
        // Event type looks like "booking.created" / "message.received".
        if (isset($flat['type']) && is_string($flat['type']) && str_contains($flat['type'], '.')) {
            unset($flat['type']);
        }

        return $flat;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onBookingCreated(array $data): void
    {
        $booking = $this->normalizeBooking($data);
        $id = (string) ($booking['booking_id'] ?? '');
        if ($id === '') {
            return;
        }

        // Event payloads are often partial — enrich from /bookings when possible.
        $booking = $this->enrichBookingFromApi($id, $booking);

        // Apply comment-derived needs immediately (wheelchair, size, floor).
        $fromComment = $this->assigner->applyMessageRequirements($booking, (string) ($booking['comment'] ?? ''));
        $booking = $fromComment['booking'];
        $this->bookings[$id] = array_merge($this->bookings[$id] ?? [], $booking);
        $this->rememberOverrides($id, $booking);
        $this->tryAssign($id, reason: 'new booking');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onBookingChanged(array $data): void
    {
        $id = (string) ($data['booking_id'] ?? '');
        if ($id === '') {
            return;
        }

        $before = $this->bookings[$id] ?? ['booking_id' => $id];
        $normalized = $this->normalizeBooking(array_merge($before, $data));
        $fromComment = $this->assigner->applyMessageRequirements($normalized, (string) ($normalized['comment'] ?? ''));
        $normalized = $fromComment['booking'];
        $normalized = $this->applyOverrides($id, $normalized);
        $this->bookings[$id] = $normalized;
        $this->rememberOverrides($id, $normalized);

        // Only reassign when requirements changed AND current room no longer fits.
        $requirementKeys = ['room_type', 'step_free', 'children', 'comment'];
        $requirementsChanged = false;
        foreach ($requirementKeys as $key) {
            if (array_key_exists($key, $data)
                && (string) ($before[$key] ?? '') !== (string) ($normalized[$key] ?? '')) {
                $requirementsChanged = true;
                break;
            }
        }

        if ($requirementsChanged || $fromComment['needs_move']) {
            $this->tryAssign($id, reason: 'booking requirements changed', allowMove: true);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onBookingCancelled(array $data): void
    {
        $id = (string) ($data['booking_id'] ?? '');
        if ($id === '') {
            return;
        }

        if (isset($this->assignments[$id])) {
            unset($this->reservedRooms[$this->assignments[$id]]);
            unset($this->assignments[$id]);
        }

        unset($this->bookings[$id], $this->waitingArrivals[$id], $this->requirementOverrides[$id]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onGuestArrived(array $data): void
    {
        $id = (string) ($data['booking_id'] ?? '');
        if ($id === '') {
            return;
        }

        $booking = array_merge($this->bookings[$id] ?? ['booking_id' => $id], $this->normalizeBooking($data), [
            'status' => 'arrived',
        ]);
        $booking = $this->enrichBookingFromApi($id, $booking);
        $booking = $this->applyOverrides($id, $booking);
        $this->bookings[$id] = $booking;
        $this->waitingArrivals[$id] = $this->clock->now();
        $this->tryAssign($id, reason: 'guest arrived', allowMove: true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onGuestCheckedOut(array $data): void
    {
        $id = (string) ($data['booking_id'] ?? '');
        $room = (string) ($data['room'] ?? ($this->assignments[$id] ?? ''));

        if ($id !== '') {
            $this->bookings[$id]['status'] = 'checked_out';
            unset($this->waitingArrivals[$id]);
            if (isset($this->assignments[$id])) {
                unset($this->reservedRooms[$this->assignments[$id]]);
            }
        }

        if ($room !== '') {
            $dirtyAt = $this->clock->now();
            $this->pendingCleans[$room] = [
                'room' => $room,
                'dirty_at' => $dirtyAt,
                'deadline' => $dirtyAt->addHours((int) config('hotel.clean_deadline_hours', 4)),
            ];
            $this->log("Room {$room} marked dirty; clean by ".$this->pendingCleans[$room]['deadline']->format('H:i'));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onMessageReceived(array $data, mixed $when): void
    {
        $messageId = (string) ($data['message_id'] ?? $data['id'] ?? $data['messageId'] ?? '');
        $text = (string) ($data['text'] ?? $data['message'] ?? $data['body'] ?? $data['content'] ?? '');
        $bookingId = $this->resolveBookingId($data, $text);

        if ($messageId === '') {
            $messageId = 'msg-'.md5($bookingId.'|'.$text.'|'.(string) $when);
        }
        if (isset($this->repliedMessages[$messageId])) {
            return;
        }

        $receivedAt = $when ? $this->clock->parse((string) $when) : $this->clock->now();

        // Booking comments / messages that change room needs must update assignment.
        if ($bookingId) {
            $booking = $this->bookings[$bookingId] ?? ['booking_id' => $bookingId];
            $applied = $this->assigner->applyMessageRequirements($booking, $text);
            $this->bookings[$bookingId] = $applied['booking'];
            $this->rememberOverrides($bookingId, $applied['booking']);

            // Always re-check assignment after a guest message — requirements may be encoded
            // only in the text (wheelchair, floor, size).
            $this->tryAssign(
                $bookingId,
                reason: $applied['reason'] ?? 'guest message',
                allowMove: true,
            );
        }

        $draft = $this->messages->compose(
            $text,
            $bookingId ? ($this->bookings[$bookingId] ?? null) : null,
            $bookingId ? ($this->assignments[$bookingId] ?? null) : null,
        );

        $replyMinutes = $draft['urgent']
            ? (int) config('hotel.urgent_message_reply_minutes', 30)
            : (int) config('hotel.message_reply_hours', 2) * 60;

        $this->pendingMessages[$messageId] = [
            'message_id' => $messageId,
            'booking_id' => $bookingId,
            'text' => $text,
            'received_at' => $receivedAt,
            'urgent' => $draft['urgent'],
            'deadline' => $receivedAt->addMinutes($replyMinutes),
            'draft' => $draft,
        ];

        if ($draft['needs_repair'] && ! empty($draft['repair_room'])) {
            $this->queueRepair((string) $draft['repair_room']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onCleaningFinished(array $data): void
    {
        $room = (string) ($data['room'] ?? '');
        if ($room === '') {
            return;
        }

        unset($this->pendingCleans[$room], $this->cleaningInProgress[$room]);
        $this->log("Cleaning finished for room {$room}");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onRepairFinished(array $data): void
    {
        $room = (string) ($data['room'] ?? '');
        if ($room === '') {
            return;
        }

        unset($this->pendingRepairs[$room], $this->repairInProgress[$room], $this->blockedRooms[$room]);
        $this->log("Repair finished for room {$room}");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onNotice(array $data, mixed $when): void
    {
        $text = (string) ($data['text'] ?? $data['message'] ?? json_encode($data));
        if ($when) {
            $this->clock->advanceTo((string) $when);
        }

        $parsed = $this->noticesHandler->parse($text, $this->clock);
        $this->notices[] = $parsed;
        $deadline = $parsed['deadline']?->format('H:i') ?? 'unknown';
        $this->log("NOTICE (deadline {$deadline}): {$text}");
    }

    private function refreshSnapshot(): void
    {
        try {
            $roomsPayload = $this->api->rooms();
            $bookingsPayload = $this->api->bookings();
        } catch (Throwable $e) {
            $this->log('Snapshot refresh failed: '.$e->getMessage());

            return;
        }

        $rooms = $this->extractList($roomsPayload, 'rooms');
        $cleanersInside = 0;
        foreach ($rooms as $room) {
            $number = (string) ($room['room'] ?? '');
            if ($number === '') {
                continue;
            }
            if ($this->assigner->cleanerInside($room)) {
                $this->cleaningInProgress[$number] = true;
                $cleanersInside++;
            } else {
                unset($this->cleaningInProgress[$number]);
            }
            if ($this->assigner->isCleanFlag($room)) {
                unset($this->pendingCleans[$number]);
            }
            if (! $this->assigner->isCleanFlag($room)
                && $this->assigner->occupiedBy($room) === null
                && ! isset($this->pendingCleans[$number])
                && ! $this->assigner->cleanerInside($room)) {
                $dirtyAt = $this->clock->now();
                $this->pendingCleans[$number] = [
                    'room' => $number,
                    'dirty_at' => $dirtyAt,
                    'deadline' => $dirtyAt->addHours((int) config('hotel.clean_deadline_hours', 4)),
                ];
            }
        }
        $this->cleaners->syncBusyFromLive($cleanersInside, (int) config('hotel.clean_minutes', 30));

        $bookings = $this->extractList($bookingsPayload, 'bookings');
        foreach ($bookings as $booking) {
            $normalized = $this->normalizeBooking($booking);
            $id = (string) ($normalized['booking_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $merged = array_merge($this->bookings[$id] ?? [], $normalized);
            $merged = $this->applyOverrides($id, $merged);
            $this->bookings[$id] = $merged;

            // Trust live assignment from API only when we do not already track one,
            // or when it matches. Never let a stale bookings report silently move guests.
            if (! empty($normalized['room'])) {
                $apiRoom = (string) $normalized['room'];
                if (! isset($this->assignments[$id])) {
                    $this->assignments[$id] = $apiRoom;
                    $this->reservedRooms[$apiRoom] = true;
                }
            }
        }
    }

    private function processArrivals(): void
    {
        $waitLimit = (int) config('hotel.arrival_wait_minutes', 30);

        foreach (array_keys($this->waitingArrivals) as $bookingId) {
            $arrivedAt = $this->waitingArrivals[$bookingId];
            $this->tryAssign($bookingId, reason: 'guest still waiting', allowMove: true);

            if (! isset($this->assignments[$bookingId]) && isset($this->waitingArrivals[$bookingId])) {
                $elapsed = $arrivedAt->diffInMinutes($this->clock->now());
                if ($elapsed >= ($waitLimit - 5)) {
                    $this->log("URGENT: guest {$bookingId} still waiting ({$elapsed}m).");
                }
            }
        }
    }

    private function processPendingAssignments(): void
    {
        foreach ($this->bookings as $id => $booking) {
            $status = strtolower((string) ($booking['status'] ?? 'booked'));
            if (in_array($status, ['cancelled', 'canceled', 'checked_out', 'no_show'], true)) {
                continue;
            }
            if (! empty($this->assignments[$id])) {
                // Unsuitable rooms are always a good reason to move.
                $this->tryAssign($id, reason: 'verify existing assignment', allowMove: true);
                continue;
            }
            if (in_array($status, ['booked', 'confirmed', 'reserved', 'arrived', ''], true)
                || isset($this->waitingArrivals[$id])) {
                $this->tryAssign($id, reason: 'unassigned booking');
            }
        }
    }

    /**
     * Assign a room. Never move a suitable room; always move an unsuitable one.
     */
    private function tryAssign(string $bookingId, string $reason = '', bool $allowMove = false): void
    {
        $booking = $this->bookings[$bookingId] ?? null;
        if (! is_array($booking)) {
            return;
        }
        $booking = $this->applyOverrides($bookingId, $booking);
        $this->bookings[$bookingId] = $booking;

        $status = strtolower((string) ($booking['status'] ?? ''));
        if (in_array($status, ['cancelled', 'canceled', 'checked_out'], true)) {
            return;
        }

        try {
            $rooms = $this->extractList($this->api->rooms(), 'rooms');
        } catch (Throwable $e) {
            $this->log('Cannot load rooms for assign: '.$e->getMessage());

            return;
        }

        $roomMap = [];
        foreach ($rooms as $room) {
            $roomMap[(string) ($room['room'] ?? '')] = $room;
        }

        $current = $this->assignments[$bookingId] ?? null;
        $needsMove = false;
        if ($current) {
            $currentRoom = $roomMap[$current] ?? [
                'room' => $current,
                'clean' => true,
                'occupied_by' => null,
                'cleaner_inside' => false,
            ];

            if ($this->assigner->isSuitable($booking, $currentRoom)) {
                unset($this->waitingArrivals[$bookingId]);

                return;
            }

            // Bad room is always a good reason to move.
            $needsMove = true;
            $allowMove = true;
            $this->log("Room {$current} unsuitable for booking {$bookingId}: {$reason}");
        }

        $reserved = $this->reservedRooms;
        if ($current) {
            unset($reserved[$current]);
        }

        foreach ($rooms as $room) {
            $number = (string) ($room['room'] ?? '');
            if ($number === '') {
                continue;
            }
            $occ = $this->assigner->occupiedBy($room);
            if ($occ !== null) {
                $guest = (string) ($booking['guest'] ?? '');
                $bookingKey = (string) ($booking['booking_id'] ?? '');
                if ($occ !== $guest && $occ !== $bookingKey) {
                    $reserved[$number] = true;
                }
            }
        }

        $choice = $this->assigner->choose($booking, $rooms, $reserved, $this->blockedRooms);

        // Free rooms held only as pre-assignments for guests who have not arrived yet.
        if ($choice === null && ($needsMove || isset($this->waitingArrivals[$bookingId]) || $allowMove)) {
            $freed = $this->reclaimPreassignedRooms($booking, $reserved);
            if ($freed > 0) {
                $choice = $this->assigner->choose($booking, $rooms, $reserved, $this->blockedRooms);
            }
        }

        if ($choice === null) {
            $prefs = $this->assigner->preferencesFor($booking);
            $this->log("No suitable room for booking {$bookingId} ({$reason}) need={$prefs['needed_type']} step_free=".($prefs['step_free'] ? 'yes' : 'no'));

            // Keep retrying and urgently prepare any dirty room that would fit.
            $this->waitingArrivals[$bookingId] ??= $this->clock->now();
            $this->queueCleaningForMatchingRooms($booking, $rooms);

            return;
        }

        if ($current === $choice) {
            unset($this->waitingArrivals[$bookingId]);

            return;
        }

        if ($current && ! $allowMove) {
            return;
        }

        try {
            $this->api->assign($bookingId, $choice);
            if ($current) {
                unset($this->reservedRooms[$current]);
            }
            $this->assignments[$bookingId] = $choice;
            $this->reservedRooms[$choice] = true;
            $this->bookings[$bookingId]['room'] = $choice;
            $this->actionsTaken++;
            $verb = $current ? 'Moved' : 'Assigned';
            $this->log("{$verb} booking {$bookingId} -> room {$choice} ({$reason})");
            unset($this->waitingArrivals[$bookingId]);
        } catch (Throwable $e) {
            $this->log("Assign failed for {$bookingId} -> {$choice}: ".$e->getMessage());
        }
    }

    /**
     * Release rooms reserved for not-yet-arrived guests so an urgent guest can take one.
     *
     * @param  array<string, mixed>  $booking
     * @param  array<string|int, true>  $reserved
     */
    private function reclaimPreassignedRooms(array $booking, array &$reserved): int
    {
        $freed = 0;
        $prefs = $this->assigner->preferencesFor($booking);

        foreach ($this->assignments as $otherId => $roomNumber) {
            if ($otherId === (string) ($booking['booking_id'] ?? '')) {
                continue;
            }
            if (isset($this->waitingArrivals[$otherId])) {
                continue; // also waiting — do not steal
            }

            $other = $this->bookings[$otherId] ?? null;
            if (! is_array($other)) {
                continue;
            }

            $status = strtolower((string) ($other['status'] ?? 'booked'));
            if (in_array($status, ['staying', 'checked_in', 'in_house', 'arrived'], true)) {
                continue;
            }

            $room = ['room' => $roomNumber, 'clean' => true, 'occupied_by' => null, 'cleaner_inside' => false];
            if (! $this->assigner->meetsHardRequirements($booking, $room, $prefs)) {
                continue;
            }

            // Only reclaim if the other guest does not strictly need this room's hard traits
            // as much — e.g. free floor-1 held by a non-step-free preassign.
            // Any not-yet-arrived pre-assignment that fits this guest can be taken.
            unset($this->assignments[$otherId], $this->reservedRooms[$roomNumber], $reserved[$roomNumber]);
            $this->log("Reclaimed preassigned room {$roomNumber} from booking {$otherId}");
            $freed++;
        }

        return $freed;
    }

    /**
     * @param  array<string, mixed>  $booking
     * @param  list<array<string, mixed>>  $rooms
     */
    private function queueCleaningForMatchingRooms(array $booking, array $rooms): void
    {
        $prefs = $this->assigner->preferencesFor($booking);
        $deadline = $this->clock->now()->addMinutes(30);

        foreach ($rooms as $room) {
            $number = (string) ($room['room'] ?? '');
            if ($number === '' || ! empty($room['occupied_by']) || ! empty($room['cleaner_inside'])) {
                continue;
            }
            if (! empty($room['clean'])) {
                continue;
            }
            // Ignore cleanliness when checking whether this room *would* fit.
            $probe = array_merge($room, ['clean' => true, 'cleaner_inside' => false, 'occupied_by' => null]);
            if (! $this->assigner->meetsHardRequirements($booking, $probe, $prefs)) {
                continue;
            }

            $existing = $this->pendingCleans[$number]['deadline'] ?? null;
            if ($existing instanceof CarbonImmutable && $existing->lessThanOrEqualTo($deadline)) {
                continue;
            }

            $this->pendingCleans[$number] = [
                'room' => $number,
                'dirty_at' => $this->clock->now(),
                'deadline' => $deadline,
            ];
            $this->log("Queued urgent clean of {$number} to free a suitable room");
        }
    }

    private function dispatchCleaning(): void
    {
        if ($this->pendingCleans === []) {
            return;
        }

        try {
            $rooms = $this->extractList($this->api->rooms(), 'rooms');
        } catch (Throwable) {
            return;
        }

        $roomMap = [];
        foreach ($rooms as $room) {
            $roomMap[(string) ($room['room'] ?? '')] = $room;
        }

        uasort($this->pendingCleans, fn ($a, $b) => $a['deadline'] <=> $b['deadline']);

        foreach ($this->pendingCleans as $roomNumber => $job) {
            if (isset($this->cleaningInProgress[$roomNumber])) {
                continue;
            }

            $room = $roomMap[$roomNumber] ?? null;
            if ($room === null) {
                continue;
            }

            // Never send a cleaner into an occupied room.
            if ($this->assigner->occupiedBy($room) !== null || $this->assigner->cleanerInside($room)) {
                continue;
            }

            if ($this->assigner->isCleanFlag($room)) {
                unset($this->pendingCleans[$roomNumber]);
                continue;
            }

            $cleanersInside = 0;
            foreach ($roomMap as $candidate) {
                if ($this->assigner->cleanerInside($candidate)) {
                    $cleanersInside++;
                }
            }
            $maxCleaners = (int) config('hotel.cleaners', 2);
            if ($cleanersInside >= $maxCleaners) {
                break;
            }

            try {
                $this->api->clean($roomNumber);
                $this->cleaners->reserve((int) config('hotel.clean_minutes', 30));
                $this->cleaningInProgress[$roomNumber] = true;
                $roomMap[$roomNumber]['cleaner_inside'] = true;
                $this->actionsTaken++;
                $this->log("Sent cleaner to room {$roomNumber}");
            } catch (Throwable $e) {
                $this->log("Clean failed for {$roomNumber}: ".$e->getMessage());
            }
        }
    }

    private function dispatchRepairs(): void
    {
        if ($this->pendingRepairs === []) {
            return;
        }

        try {
            $rooms = $this->extractList($this->api->rooms(), 'rooms');
        } catch (Throwable) {
            return;
        }

        $roomMap = [];
        foreach ($rooms as $room) {
            $roomMap[(string) ($room['room'] ?? '')] = $room;
        }

        uasort($this->pendingRepairs, fn ($a, $b) => $a['deadline'] <=> $b['deadline']);

        foreach ($this->pendingRepairs as $roomNumber => $job) {
            if (isset($this->repairInProgress[$roomNumber])) {
                continue;
            }

            $room = $roomMap[$roomNumber] ?? null;
            // Prefer empty rooms, but still attempt if guest reported a problem while staying.
            if ($room && ! empty($room['cleaner_inside'])) {
                continue;
            }

            if (! $this->repairers->availableNow()) {
                break;
            }

            try {
                $this->api->repair($roomNumber);
                $this->repairers->reserve((int) config('hotel.repair_minutes', 45));
                $this->repairInProgress[$roomNumber] = true;
                $this->actionsTaken++;
                $this->log("Sent repair person to room {$roomNumber}");
            } catch (Throwable $e) {
                $this->log("Repair failed for {$roomNumber}: ".$e->getMessage());
            }
        }
    }

    private function processMessages(): void
    {
        if ($this->pendingMessages === []) {
            return;
        }

        uasort($this->pendingMessages, function ($a, $b) {
            return [$b['urgent'], $a['deadline']] <=> [$a['urgent'], $b['deadline']];
        });

        foreach ($this->pendingMessages as $messageId => $pending) {
            if (isset($this->repliedMessages[$messageId])) {
                unset($this->pendingMessages[$messageId]);
                continue;
            }

            $bookingId = $pending['booking_id'];
            $draft = $pending['draft'] ?? $this->messages->compose(
                $pending['text'],
                $bookingId ? ($this->bookings[$bookingId] ?? null) : null,
                $bookingId ? ($this->assignments[$bookingId] ?? null) : null,
            );

            try {
                $this->api->reply(
                    $messageId,
                    $draft['text'],
                    $draft['topics'],
                    $draft['escalate'],
                );
                $this->repliedMessages[$messageId] = true;
                unset($this->pendingMessages[$messageId]);
                $this->actionsTaken++;
                $escalate = $draft['escalate'] ? 'escalate=true' : 'escalate=false';
                $this->log("Replied to message {$messageId} ({$escalate}) topics=".implode(',', $draft['topics']));

                if ($draft['needs_repair'] && ! empty($draft['repair_room'])) {
                    $this->queueRepair((string) $draft['repair_room']);
                }
            } catch (Throwable $e) {
                $this->log("Reply failed for {$messageId}: ".$e->getMessage());
            }
        }
    }

    private function processNotices(): void
    {
        if ($this->notices === []) {
            return;
        }

        $remaining = [];

        foreach ($this->notices as $notice) {
            $handled = $this->handleNoticeActions($notice);
            if (! $handled) {
                $remaining[] = $notice;
            }
        }

        $this->notices = $remaining;
    }

    /**
     * @param  array<string, mixed>  $notice
     */
    private function handleNoticeActions(array $notice): bool
    {
        $rooms = array_values(array_filter(
            $notice['rooms'] ?? [],
            fn ($room) => $this->isValidHotelRoom((string) $room),
        ));
        $floors = $notice['floors'] ?? [];

        try {
            $allRooms = $this->extractList($this->api->rooms(), 'rooms');
        } catch (Throwable $e) {
            $this->log('Notice handling could not load rooms: '.$e->getMessage());

            return false;
        }

        if ($rooms === [] && $floors !== []) {
            foreach ($allRooms as $room) {
                if (in_array($this->assigner->floorOf($room), $floors, true)) {
                    $rooms[] = (string) $room['room'];
                }
            }
            $rooms = array_values(array_unique($rooms));
        }

        // "Make ready" with no room numbers → every dirty free room is in scope.
        if ($rooms === [] && ! empty($notice['clean_rooms'])) {
            foreach ($allRooms as $room) {
                $number = (string) ($room['room'] ?? '');
                if ($number !== '' && empty($room['clean']) && empty($room['occupied_by'])) {
                    $rooms[] = $number;
                }
            }
        }

        if ($rooms === [] && empty($notice['move_guests'])) {
            $this->log('Notice had no actionable rooms yet; will retry.');

            return false;
        }

        $deadline = $notice['deadline'] instanceof CarbonImmutable
            ? $notice['deadline']
            : $this->clock->now()->addMinutes(60);

        foreach ($rooms as $roomNumber) {
            if (! empty($notice['block_rooms']) && ! empty($notice['repair_rooms'])) {
                $this->blockedRooms[$roomNumber] = true;
            }
            if (! empty($notice['clean_rooms'])) {
                $this->pendingCleans[$roomNumber] = [
                    'room' => $roomNumber,
                    'dirty_at' => $this->clock->now(),
                    'deadline' => $deadline,
                ];
                unset($this->cleaningInProgress[$roomNumber]);
            }
            if (! empty($notice['repair_rooms'])) {
                $this->queueRepair($roomNumber, $deadline);
            }
        }

        if (! empty($notice['move_guests'])) {
            $this->relocateGuestsFrom($rooms, $allRooms);
        }

        // Keep notice active until rooms are actually clean or deadline passes.
        $this->dispatchCleaning();
        $this->dispatchRepairs();

        $stillDirty = false;
        foreach ($rooms as $roomNumber) {
            foreach ($allRooms as $room) {
                if ((string) ($room['room'] ?? '') !== $roomNumber) {
                    continue;
                }
                if (empty($room['clean']) && ! empty($notice['clean_rooms'])) {
                    $stillDirty = true;
                }
            }
        }

        // Refresh once more after dispatch attempts.
        try {
            $allRooms = $this->extractList($this->api->rooms(), 'rooms');
            $stillDirty = false;
            foreach ($rooms as $roomNumber) {
                foreach ($allRooms as $room) {
                    if ((string) ($room['room'] ?? '') !== $roomNumber) {
                        continue;
                    }
                    if (empty($room['clean']) && empty($room['cleaner_inside']) && ! empty($notice['clean_rooms'])) {
                        $stillDirty = true;
                    }
                }
            }
        } catch (Throwable) {
            $stillDirty = true;
        }

        $this->log('Handled notice actions for rooms: '.implode(',', $rooms).($stillDirty ? ' (still dirty)' : ' (ready/in progress)'));
        $this->actionsTaken++;

        // Retry on later ticks while deadline remains and rooms are not ready.
        if ($stillDirty && $notice['deadline'] instanceof CarbonImmutable && $this->clock->now()->lessThan($notice['deadline'])) {
            return false;
        }

        return true;
    }

    private function isValidHotelRoom(string $room): bool
    {
        return (bool) preg_match('/^[1-4]0[1-5]$/', $room);
    }

    /**
     * @param  list<string>  $rooms
     * @param  list<array<string, mixed>>  $allRooms
     */
    private function relocateGuestsFrom(array $rooms, array $allRooms): void
    {
        $targets = array_fill_keys($rooms, true);

        foreach ($this->assignments as $bookingId => $room) {
            if (! isset($targets[$room])) {
                continue;
            }

            $booking = $this->bookings[$bookingId] ?? ['booking_id' => $bookingId, 'room_type' => ''];
            unset($this->reservedRooms[$room], $this->assignments[$bookingId]);
            $this->blockedRooms[$room] = true;

            $reserved = $this->reservedRooms;
            foreach ($allRooms as $candidate) {
                if (! empty($candidate['occupied_by'])) {
                    $reserved[(string) $candidate['room']] = true;
                }
            }

            $choice = $this->assigner->choose($booking, $allRooms, $reserved, $this->blockedRooms);
            if ($choice === null) {
                $this->log("Could not relocate booking {$bookingId} out of room {$room}");
                continue;
            }

            try {
                $this->api->assign($bookingId, $choice);
                $this->assignments[$bookingId] = $choice;
                $this->reservedRooms[$choice] = true;
                $this->actionsTaken++;
                $this->log("Moved booking {$bookingId}: {$room} -> {$choice} (notice)");
            } catch (Throwable $e) {
                $this->log("Move failed for {$bookingId}: ".$e->getMessage());
            }
        }
    }

    private function queueRepair(string $room, ?CarbonImmutable $deadline = null): void
    {
        if ($room === '' || isset($this->repairInProgress[$room])) {
            return;
        }

        $reportedAt = $this->clock->now();
        $this->pendingRepairs[$room] = [
            'room' => $room,
            'reported_at' => $reportedAt,
            'deadline' => $deadline ?? $reportedAt->addHours((int) config('hotel.repair_deadline_hours', 2)),
        ];
    }

    private function pastDayEnd(): bool
    {
        $end = (string) config('hotel.day_end', '22:00');
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $end, $m)) {
            return false;
        }

        $now = $this->clock->now();
        $dayEnd = $now->setTime((int) $m[1], (int) $m[2]);

        return $now->greaterThanOrEqualTo($dayEnd);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeBooking(array $data): array
    {
        return $this->assigner->normalizeBookingPayload($data);
    }

    /**
     * Merge fuller booking details from GET /bookings when the event payload is thin.
     *
     * @param  array<string, mixed>  $booking
     * @return array<string, mixed>
     */
    private function enrichBookingFromApi(string $bookingId, array $booking): array
    {
        try {
            $payload = $this->api->bookings();
        } catch (Throwable) {
            return $booking;
        }

        foreach ($this->extractList($payload, 'bookings') as $row) {
            $normalized = $this->normalizeBooking($row);
            if ((string) ($normalized['booking_id'] ?? '') !== $bookingId) {
                continue;
            }

            // API details fill gaps; local/event values win when already set more specifically.
            foreach (['room_type', 'step_free', 'children', 'comment', 'guest', 'nights', 'adults'] as $key) {
                if (! array_key_exists($key, $booking) || $booking[$key] === null || $booking[$key] === '') {
                    if (array_key_exists($key, $normalized)) {
                        $booking[$key] = $normalized[$key];
                    }
                }
            }

            // Always take the larger room requirement if the two disagree.
            if (isset($normalized['room_type'], $booking['room_type'])) {
                if ($this->assigner->typeRank((string) $normalized['room_type']) > $this->assigner->typeRank((string) $booking['room_type'])) {
                    $booking['room_type'] = $normalized['room_type'];
                }
            }
            if ($this->assigner->coerceBool($normalized['step_free'] ?? false)) {
                $booking['step_free'] = true;
            }
            if (! empty($normalized['comment'])) {
                $booking['comment'] = trim((string) ($booking['comment'] ?? '').' '.$normalized['comment']);
            }

            break;
        }

        return $this->normalizeBooking($booking);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveBookingId(array $data, string $text = ''): ?string
    {
        foreach (['booking_id', 'bookingId', 'booking'] as $key) {
            if (! isset($data[$key]) || is_array($data[$key])) {
                continue;
            }
            $id = trim((string) $data[$key]);
            if ($id !== '') {
                return $id;
            }
        }

        if (isset($data['booking']) && is_array($data['booking']) && isset($data['booking']['booking_id'])) {
            return (string) $data['booking']['booking_id'];
        }

        $guest = strtolower(trim((string) ($data['guest'] ?? $data['guest_name'] ?? '')));
        if ($guest === '' && preg_match('/^([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)\b/', $text, $m)) {
            $guest = strtolower($m[1]);
        }

        if ($guest === '') {
            return null;
        }

        foreach ($this->bookings as $id => $booking) {
            $name = strtolower(trim((string) ($booking['guest'] ?? '')));
            if ($name !== '' && ($name === $guest || str_contains($name, $guest) || str_contains($guest, $name))) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $booking
     */
    private function rememberOverrides(string $bookingId, array $booking): void
    {
        $existing = $this->requirementOverrides[$bookingId] ?? [];

        if (array_key_exists('room_type', $booking)) {
            $existingType = $this->assigner->normalizeBookedType((string) ($existing['room_type'] ?? 'single'));
            $newType = $this->assigner->normalizeBookedType((string) $booking['room_type']);
            if ($this->assigner->typeRank($newType) >= $this->assigner->typeRank($existingType)) {
                $existing['room_type'] = $newType;
            }
        }

        if ($this->assigner->coerceBool($booking['step_free'] ?? false)) {
            $existing['step_free'] = true;
        }

        if (! empty($booking['comment'])) {
            $existing['comment'] = trim(($existing['comment'] ?? '').' '.(string) $booking['comment']);
        }

        $this->requirementOverrides[$bookingId] = $existing;
    }

    /**
     * @param  array<string, mixed>  $booking
     * @return array<string, mixed>
     */
    private function applyOverrides(string $bookingId, array $booking): array
    {
        $override = $this->requirementOverrides[$bookingId] ?? null;
        if ($override === null) {
            return $booking;
        }

        if (isset($override['room_type'])) {
            $apiType = $this->assigner->normalizeBookedType((string) ($booking['room_type'] ?? 'single'));
            $overrideType = $this->assigner->normalizeBookedType((string) $override['room_type']);
            if ($this->assigner->typeRank($overrideType) > $this->assigner->typeRank($apiType)) {
                $booking['room_type'] = $overrideType;
            }
        }

        if (! empty($override['step_free'])) {
            $booking['step_free'] = true;
        }

        if (! empty($override['comment'])) {
            $booking['comment'] = trim((string) ($booking['comment'] ?? '').' '.$override['comment']);
        }

        return $booking;
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function extractList(array $payload, string $key): array
    {
        if (array_is_list($payload)) {
            /** @var list<array<string, mixed>> $payload */
            return $payload;
        }

        $list = $payload[$key] ?? [];

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    private function log(string $message): void
    {
        $line = '['.$this->clock->now()->format('H:i:s').'] '.$message;

        if ($this->logger) {
            ($this->logger)($line);
        }

        Log::info($message);
    }
}
