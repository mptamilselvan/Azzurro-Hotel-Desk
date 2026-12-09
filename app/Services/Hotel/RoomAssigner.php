<?php

namespace App\Services\Hotel;

/**
 * Hotel layout:
 * - 20 rooms on floors 1–4 (e.g. 304 is floor 3)
 * - Ending digit 1 or 2 = single, 3 or 4 = double, 5 = family
 * - Guests may get a bigger room than booked, never smaller
 * - step_free guests must be on floor 1
 */
class RoomAssigner
{
    private const TYPE_RANK = [
        'single' => 1,
        'double' => 2,
        'family' => 3,
    ];

    /**
     * @param  array<string, mixed>  $booking
     * @param  list<array<string, mixed>>  $rooms
     * @param  array<string|int, true>  $reservedRooms
     * @param  array<string|int, true>  $blockedRooms
     */
    public function choose(array $booking, array $rooms, array $reservedRooms = [], array $blockedRooms = []): ?string
    {
        $prefs = $this->preferencesFor($booking);
        $candidates = [];

        foreach ($rooms as $room) {
            $number = (string) ($room['room'] ?? '');
            if ($number === '' || isset($reservedRooms[$number]) || isset($blockedRooms[$number])) {
                continue;
            }

            if (! $this->isAssignable($room)) {
                continue;
            }

            if (! $this->meetsHardRequirements($booking, $room, $prefs)) {
                continue;
            }

            $candidates[] = [
                'room' => $number,
                'score' => $this->scoreRoom($room, $prefs),
                'floor' => $this->floorOf($room),
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, function (array $a, array $b): int {
            return [$b['score'], $a['floor'], $a['room']] <=> [$a['score'], $b['floor'], $b['room']];
        });

        return (string) $candidates[0]['room'];
    }

    /**
     * @param  array<string, mixed>  $booking
     * @param  array<string, mixed>|null  $room
     */
    public function isSuitable(array $booking, ?array $room): bool
    {
        if ($room === null) {
            return false;
        }

        $occupiedBy = $this->occupiedBy($room);
        $guest = (string) ($booking['guest'] ?? '');
        $bookingId = (string) ($booking['booking_id'] ?? '');
        $occupiedByUs = $occupiedBy !== null
            && (
                ($guest !== '' && $occupiedBy === $guest)
                || ($bookingId !== '' && $occupiedBy === $bookingId)
            );

        if ($occupiedBy !== null && ! $occupiedByUs) {
            return false;
        }

        if (! $occupiedByUs) {
            if (! $this->isCleanFlag($room)) {
                return false;
            }
            if ($this->cleanerInside($room)) {
                return false;
            }
        }

        return $this->meetsHardRequirements($booking, $room, $this->preferencesFor($booking));
    }

    /**
     * @param  array<string, mixed>  $room
     */
    public function isAssignable(array $room): bool
    {
        if ($this->occupiedBy($room) !== null) {
            return false;
        }

        if (! $this->isCleanFlag($room)) {
            return false;
        }

        if ($this->cleanerInside($room)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $room
     */
    public function isCleanFlag(array $room): bool
    {
        if (! array_key_exists('clean', $room)) {
            return true;
        }

        return $this->coerceBool($room['clean']);
    }

    /**
     * @param  array<string, mixed>  $room
     */
    public function cleanerInside(array $room): bool
    {
        if (! array_key_exists('cleaner_inside', $room)) {
            return false;
        }

        return $this->coerceBool($room['cleaner_inside']);
    }

    /**
     * @param  array<string, mixed>  $room
     */
    public function occupiedBy(array $room): ?string
    {
        $value = $room['occupied_by'] ?? null;
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        if (is_string($value) && in_array(strtolower($value), ['null', 'none', 'false', '0'], true)) {
            return null;
        }

        return (string) $value;
    }

    public function typeFromRoomNumber(string $room): string
    {
        $last = substr((string) $room, -1);

        return match ($last) {
            '1', '2' => 'single',
            '3', '4' => 'double',
            '5' => 'family',
            default => 'single',
        };
    }

    public function floorFromNumber(string $room): int
    {
        if (preg_match('/^(\d)/', (string) $room, $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    /**
     * @param  array<string, mixed>  $room
     */
    public function floorOf(array $room): int
    {
        // Layout rule is authoritative: first digit of room number.
        $number = (string) ($room['room'] ?? '');
        if ($number !== '') {
            return $this->floorFromNumber($number);
        }

        return (int) ($room['floor'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $room
     */
    public function typeOf(array $room): string
    {
        $number = (string) ($room['room'] ?? '');
        if ($number !== '') {
            return $this->typeFromRoomNumber($number);
        }

        return $this->normalizeBookedType((string) ($room['type'] ?? 'single'));
    }

    /**
     * @param  array<string, mixed>  $booking
     * @return array{booking: array<string, mixed>, needs_move: bool, reason: ?string}
     */
    public function applyMessageRequirements(array $booking, string $messageText): array
    {
        $text = strtolower(trim($messageText));
        $changed = false;
        $reason = null;
        $comment = strtolower((string) ($booking['comment'] ?? ''));

        if ($this->mentions($text, [
            'bigger bed', 'bigger room', 'larger bed', 'larger room', 'need a bigger',
            'joining me', 'joining us', 'extra person', 'another person', 'too small',
            'upgrade', 'family room', 'double bed', 'two beds',
        ])) {
            $current = $this->normalizeBookedType((string) ($booking['room_type'] ?? 'single'));
            $upgraded = $this->upgradeType($current, $text);
            if ($this->typeRank($upgraded) > $this->typeRank($current)) {
                $booking['room_type'] = $upgraded;
                $changed = true;
                $reason = 'guest requested larger room/bed';
            }
            $extra = 'needs larger bed/room';
            if (! str_contains($comment, $extra)) {
                $booking['comment'] = trim(($booking['comment'] ?? '').' '.$extra);
                $comment = strtolower((string) $booking['comment']);
                $changed = true;
                $reason ??= $extra;
            }
        }

        if (preg_match('/\bfloor(?:s)?\s+(\d+)\s+or\s+higher\b/', $text, $m)
            || preg_match('/\b(?:at least|minimum|min)\s+floor\s+(\d+)\b/', $text, $m)
            || preg_match('/\bon\s+floor\s+(\d+)\s+or\s+(?:above|higher)\b/', $text, $m)) {
            $min = (int) $m[1];
            $tag = "min floor {$min}";
            if (! str_contains($comment, $tag)) {
                $booking['comment'] = trim(($booking['comment'] ?? '').' '.$tag);
                $comment = strtolower((string) $booking['comment']);
                $changed = true;
                $reason = $tag;
            }
        } elseif ($this->mentions($text, ['street noise', 'noise keeps', 'too noisy', 'keep me awake', 'quiet floor', 'higher floor'])) {
            $tag = 'min floor 3';
            if (! str_contains($comment, 'min floor')) {
                $booking['comment'] = trim(($booking['comment'] ?? '').' '.$tag);
                $changed = true;
                $reason = 'quiet/high floor requested';
            }
        }

        // Max floor: "nothing above the second floor", "no higher than floor 2", fear of heights.
        $maxFloor = $this->extractMaxFloor($text);
        if ($maxFloor !== null) {
            $tag = "max floor {$maxFloor}";
            if (! str_contains($comment, $tag)) {
                $booking['comment'] = trim(($booking['comment'] ?? '').' '.$tag);
                $comment = strtolower((string) $booking['comment']);
                $changed = true;
                $reason = $tag;
            }
        } elseif ($this->mentions($text, ['scared of heights', 'afraid of heights', 'fear of heights', 'acrophobia', 'not too high', 'low floor please'])) {
            $tag = 'max floor 2';
            if (! str_contains($comment, 'max floor')) {
                $booking['comment'] = trim(($booking['comment'] ?? '').' '.$tag);
                $changed = true;
                $reason = $tag;
            }
        }

        if ($this->mentions($text, [
            'cannot use stairs', 'can\'t use stairs', 'no stairs', 'wheelchair',
            'step free', 'step-free', 'accessible', 'uses a wheelchair', 'in a wheelchair',
            'mobility', 'disabled access', 'crutches', 'crutch', 'knee surgery',
            'can\'t manage a single step', 'cannot manage a single step', 'single step',
            'can\'t walk', 'cannot walk', 'unable to walk', 'no steps',
        ])) {
            if (! $this->coerceBool($booking['step_free'] ?? false)) {
                $booking['step_free'] = true;
                $changed = true;
                $reason = 'step-free required';
            }
            if (! str_contains($comment, 'wheelchair') && ! str_contains($comment, 'step-free')) {
                $booking['comment'] = trim(($booking['comment'] ?? '').' wheelchair step-free');
                $changed = true;
                $reason ??= 'step-free required';
            }
        }

        return [
            'booking' => $booking,
            'needs_move' => $changed,
            'reason' => $reason,
        ];
    }

    /**
     * Parse "nothing above the second floor" / "no higher than floor 2" / "floor 2 or below".
     */
    public function extractMaxFloor(string $text): ?int
    {
        $text = strtolower($text);

        if (preg_match('/\bmax floor\s+(\d+)\b/', $text, $m)) {
            return (int) $m[1];
        }

        if (preg_match('/\bnothing above (?:the )?(\d+)(?:st|nd|rd|th)?\s*floor\b/', $text, $m)
            || preg_match('/\bnothing above (?:the )?(first|second|third|fourth)\s+floor\b/', $text, $m)
            || preg_match('/\bno(?:thing)? (?:higher|above) than (?:floor\s+)?(\d+)\b/', $text, $m)
            || preg_match('/\bno(?:thing)? (?:higher|above) than (?:the )?(first|second|third|fourth)\s+floor\b/', $text, $m)
            || preg_match('/\bfloor\s+(\d+)\s+or\s+(?:below|lower)\b/', $text, $m)
            || preg_match('/\b(first|second|third|fourth)\s+floor\s+or\s+(?:below|lower)\b/', $text, $m)
            || preg_match('/\bnot above (?:the )?(\d+)(?:st|nd|rd|th)?\s*floor\b/', $text, $m)
            || preg_match('/\bnot above (?:the )?(first|second|third|fourth)\s+floor\b/', $text, $m)) {
            return $this->floorWordToNumber($m[1]);
        }

        return null;
    }

    private function floorWordToNumber(string $value): int
    {
        return match (strtolower($value)) {
            'first', '1st', '1' => 1,
            'second', '2nd', '2' => 2,
            'third', '3rd', '3' => 3,
            'fourth', '4th', '4' => 4,
            default => (int) $value,
        };
    }

    /**
     * @param  array<string, mixed>  $booking
     * @return array{
     *     step_free: bool,
     *     min_floor: ?int,
     *     max_floor: ?int,
     *     quiet: bool,
     *     high_floor: bool,
     *     low_floor: bool,
     *     family: bool,
     *     needed_type: string,
     *     min_rank: int
     * }
     */
    public function preferencesFor(array $booking): array
    {
        $comment = strtolower((string) ($booking['comment'] ?? ''));
        $stepFree = $this->coerceBool($booking['step_free'] ?? false)
            || $this->mentions($comment, [
                'step free', 'step-free', 'wheelchair', 'accessible', 'no stairs',
                'cannot use stairs', 'can\'t use stairs', 'uses a wheelchair', 'mobility',
                'crutches', 'crutch', 'knee surgery', 'single step', 'no steps',
            ]);

        $minFloor = null;
        $maxFloor = null;

        if (preg_match('/\bmin floor\s+(\d+)\b/', $comment, $m)) {
            $minFloor = (int) $m[1];
        } elseif (preg_match('/\bfloor(?:s)?\s+(\d+)\s+or\s+higher\b/', $comment, $m)) {
            $minFloor = (int) $m[1];
        } elseif (preg_match('/\bon\s+floor\s+(\d+)\s+or\s+(?:above|higher)\b/', $comment, $m)) {
            $minFloor = (int) $m[1];
        }

        if ($minFloor === null && $this->mentions($comment, ['street noise', 'keeps me awake', 'keep me awake'])) {
            $minFloor = 3;
        }

        if (preg_match('/\bmax floor\s+(\d+)\b/', $comment, $m)) {
            $maxFloor = (int) $m[1];
        } else {
            $maxFloor = $this->extractMaxFloor($comment);
        }

        if ($maxFloor === null && $this->mentions($comment, ['scared of heights', 'afraid of heights', 'fear of heights', 'acrophobia'])) {
            $maxFloor = 2;
        }

        if ($stepFree) {
            $minFloor = 1;
            $maxFloor = 1;
        }

        if ($this->mentions($comment, ['ground floor', 'low floor', 'near lobby', 'near reception']) && ! $stepFree) {
            $maxFloor = min($maxFloor ?? 1, 1);
        }

        $neededType = $this->normalizeBookedType((string) ($booking['room_type'] ?? $booking['type'] ?? 'single'));
        $children = (int) ($booking['children'] ?? 0);
        $family = $children > 0 || $this->mentions($comment, ['family', 'children', 'kids', 'cot', 'crib', 'larger room', 'bigger room', 'joining']);

        if ($children > 0 && $this->typeRank($neededType) < $this->typeRank('family')) {
            $neededType = 'family';
        }

        if ($this->mentions($comment, ['larger bed', 'bigger bed', 'needs larger', 'double bed', 'two adults'])) {
            $neededType = $this->upgradeType($neededType, $comment);
        }

        // Comment explicitly naming a size should raise the minimum.
        if ($this->mentions($comment, ['family room', 'need family', 'booked family']) && $this->typeRank($neededType) < 3) {
            $neededType = 'family';
        }
        if ($this->mentions($comment, ['double room', 'need double', 'booked double']) && $this->typeRank($neededType) < 2) {
            $neededType = 'double';
        }

        return [
            'step_free' => $stepFree,
            'min_floor' => $minFloor,
            'max_floor' => $maxFloor,
            'quiet' => $this->mentions($comment, ['quiet', 'peaceful', 'noise', 'silent', 'street']),
            'high_floor' => $minFloor !== null || $this->mentions($comment, ['high floor', 'top floor', 'upper floor', 'view']),
            'low_floor' => $maxFloor !== null && $maxFloor <= 1 && ! $stepFree,
            'family' => $family,
            'needed_type' => $neededType,
            'min_rank' => $this->typeRank($neededType),
        ];
    }

    /**
     * @param  array<string, mixed>  $booking
     * @param  array<string, mixed>  $room
     * @param  array<string, mixed>|null  $prefs
     */
    public function meetsHardRequirements(array $booking, array $room, ?array $prefs = null): bool
    {
        $prefs ??= $this->preferencesFor($booking);
        $floor = $this->floorOf($room);
        $type = $this->typeOf($room);

        if ($prefs['step_free'] && $floor !== 1) {
            return false;
        }

        if ($prefs['min_floor'] !== null && $floor < (int) $prefs['min_floor']) {
            return false;
        }

        if ($prefs['max_floor'] !== null && $floor > (int) $prefs['max_floor']) {
            return false;
        }

        if ($this->typeRank($type) < (int) $prefs['min_rank']) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $room
     * @param  array<string, mixed>  $prefs
     */
    private function scoreRoom(array $room, array $prefs): int
    {
        $score = 100;
        $floor = $this->floorOf($room);
        $type = $this->typeOf($room);
        $rank = $this->typeRank($type);
        $neededRank = (int) $prefs['min_rank'];

        if ($prefs['step_free'] && $floor === 1) {
            $score += 50;
        }

        // Keep floor 1 free for step-free guests when this guest does not need it.
        if (! $prefs['step_free'] && $floor === 1) {
            $score -= 30;
        }

        if ($prefs['quiet'] || $prefs['high_floor']) {
            $score += $floor * 8;
        }

        if ($prefs['min_floor'] !== null && $floor >= (int) $prefs['min_floor']) {
            $score += 30;
        }

        if ($prefs['low_floor'] || $prefs['max_floor'] !== null) {
            $score += max(0, 40 - ($floor * 10));
        }

        if ($rank === $neededRank) {
            $score += 40;
        } else {
            $score += 20 - (($rank - $neededRank) * 5);
        }

        if ($prefs['family'] && $type === 'family') {
            $score += 15;
        }

        if (! empty($room['clean'])) {
            $score += 5;
        }

        return $score;
    }

    private function upgradeType(string $current, string $context): string
    {
        $current = $this->normalizeBookedType($current);

        if ($this->mentions($context, ['family', 'children', 'kids', 'joining'])) {
            return 'family';
        }

        return match ($current) {
            'single' => 'double',
            'double' => 'family',
            default => 'family',
        };
    }

    public function typeRank(string $type): int
    {
        $type = $this->normalizeBookedType($type);

        return self::TYPE_RANK[$type] ?? 1;
    }

    public function normalizeBookedType(string $type): string
    {
        $type = strtolower(trim(str_replace(['_', '-'], ' ', $type)));

        if ($type === '') {
            return 'single';
        }

        if (preg_match('/\b(family|suite|fam)\b/', $type) || $type === 'f' || $type === '3') {
            return 'family';
        }

        if (preg_match('/\b(double|twin|queen|king|dbl|twn|standard|deluxe|superior)\b/', $type) || $type === 'd' || $type === '2') {
            return 'double';
        }

        if (preg_match('/\b(single|sgl)\b/', $type) || $type === 's' || $type === '1') {
            return 'single';
        }

        // Unknown non-empty labels are more often mid-size than true singles.
        return 'double';
    }

    public function coerceBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'y', 'on'], true);
    }

    /**
     * Normalize booking payload fields from events/API.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalizeBookingPayload(array $data): array
    {
        if (isset($data['booking']) && is_array($data['booking'])) {
            $data = array_merge($data, $data['booking']);
        }

        $aliases = [
            'booking_id' => ['bookingId', 'id'],
            'room_type' => ['roomType', 'type'],
            'step_free' => ['stepFree', 'step-free', 'accessible'],
            'children' => ['kids', 'child_count', 'childCount'],
            'guest' => ['guest_name', 'guestName', 'name'],
            'comment' => ['notes', 'note', 'special_requests', 'requests'],
        ];
        foreach ($aliases as $canonical => $keys) {
            if (isset($data[$canonical])) {
                continue;
            }
            foreach ($keys as $key) {
                if (isset($data[$key])) {
                    $data[$canonical] = $data[$key];
                    break;
                }
            }
        }

        if (isset($data['room_type'])) {
            $data['room_type'] = $this->normalizeBookedType((string) $data['room_type']);
        }

        if (array_key_exists('step_free', $data)) {
            $data['step_free'] = $this->coerceBool($data['step_free']);
        }

        if (array_key_exists('children', $data)) {
            $data['children'] = (int) $data['children'];
        }

        // Party size hints: more than 2 people need at least a double/family.
        $adults = (int) ($data['adults'] ?? $data['adult_count'] ?? 0);
        $party = $adults + (int) ($data['children'] ?? 0);
        if ($party >= 3 && $this->typeRank((string) ($data['room_type'] ?? 'single')) < 3) {
            $data['room_type'] = 'family';
        } elseif ($party === 2 && $this->typeRank((string) ($data['room_type'] ?? 'single')) < 2) {
            $data['room_type'] = 'double';
        }

        return $data;
    }

    /**
     * @param  list<string>  $needles
     */
    private function mentions(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}
