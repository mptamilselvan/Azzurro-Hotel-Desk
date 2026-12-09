<?php

namespace App\Console\Commands;

use App\Services\Hotel\HotelApiClient;
use App\Services\Hotel\MessageResponder;
use Illuminate\Console\Command;
use Throwable;

class HotelApiCommand extends Command
{
    protected $signature = 'hotel:api
        {action : rooms|bookings|events|assign|clean|repair|reply}
        {--after=0 : Event cursor for events}
        {--booking= : booking_id for assign}
        {--room= : room number}
        {--message= : message_id for reply}
        {--text= : reply text}
        {--topics=question : comma-separated topics}
        {--escalate : set escalate true}
        {--auto-reply : draft reply with MessageResponder}';

    protected $description = 'Call hotel API endpoints by hand during a live day';

    public function handle(HotelApiClient $api, MessageResponder $responder): int
    {
        $action = strtolower((string) $this->argument('action'));

        try {
            $result = match ($action) {
                'rooms' => $api->rooms(),
                'bookings' => $api->bookings(),
                'events' => $api->events($this->option('after') ?? 0),
                'assign' => $api->assign((string) $this->option('booking'), (string) $this->option('room')),
                'clean' => $api->clean((string) $this->option('room')),
                'repair' => $api->repair((string) $this->option('room')),
                'reply' => $this->reply($api, $responder),
                default => throw new \InvalidArgumentException("Unknown action [{$action}]"),
            };
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function reply(HotelApiClient $api, MessageResponder $responder): array
    {
        $messageId = (string) $this->option('message');
        $text = (string) ($this->option('text') ?? '');
        $topics = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('topics')))));
        $escalate = (bool) $this->option('escalate');

        if ($this->option('auto-reply')) {
            $draft = $responder->compose($text !== '' ? $text : 'question');
            $text = $draft['text'];
            $topics = $draft['topics'];
            $escalate = $draft['escalate'];
        }

        return $api->reply($messageId, $text, $topics, $escalate);
    }
}
