<?php

namespace App\Services\Hotel;

use Carbon\CarbonImmutable;

class NoticeHandler
{
    /**
     * @return array{
     *     text: string,
     *     deadline: ?CarbonImmutable,
     *     rooms: list<string>,
     *     floors: list<int>,
     *     actions: list<string>,
     *     move_guests: bool,
     *     block_rooms: bool,
     *     clean_rooms: bool,
     *     repair_rooms: bool
     * }
     */
    public function parse(string $text, HotelClock $clock): array
    {
        $lower = strtolower($text);
        $deadline = $this->extractDeadline($text, $clock);
        $rooms = $this->extractRooms($text);
        $floors = $this->extractFloors($text);

        $actions = [];
        $moveGuests = $this->mentions($lower, [
            'evacuate', 'move guest', 'move the guest', 'relocate', 'vacate',
            'cannot stay', 'must leave', 'get guests out', 'clear the room',
        ]);
        $blockRooms = $this->mentions($lower, [
            'out of order', 'unusable', 'closed', 'do not use', 'block',
            'flood', 'fire', 'gas', 'structural', 'unsafe',
        ]);
        $cleanRooms = $this->mentions($lower, [
            'clean', 'spill', 'mess', 'housekeeping', 'sanitize', 'ready',
            'prepare', 'make up', 'turnover', 'not ready',
        ]);
        $repairRooms = $this->mentions($lower, [
            'repair', 'fix', 'engineer', 'maintenance', 'broken', 'leak', 'flood', 'power',
        ]);
        $prepareRooms = $this->mentions($lower, [
            'ready', 'prepare', 'make ready', 'must be ready', 'rooms ready', 'make up the room',
        ]);

        if ($moveGuests) {
            $actions[] = 'move_guests';
        }
        if ($blockRooms) {
            $actions[] = 'block_rooms';
        }
        if ($cleanRooms || $prepareRooms) {
            $cleanRooms = true;
            $actions[] = 'clean_rooms';
        }
        if ($repairRooms) {
            $actions[] = 'repair_rooms';
        }

        // "Make rooms ready" notices: clean (and repair if damaged), do not block unless unsafe.
        if ($prepareRooms && ! $blockRooms) {
            $cleanRooms = true;
            if (! in_array('clean_rooms', $actions, true)) {
                $actions[] = 'clean_rooms';
            }
        }

        // Default for vague urgent notices mentioning rooms/floors.
        if ($actions === [] && ($rooms !== [] || $floors !== [])) {
            if ($this->mentions($lower, ['ready', 'prepare', 'clean', 'housekeeping'])) {
                $cleanRooms = true;
                $actions[] = 'clean_rooms';
            } else {
                $actions[] = 'block_rooms';
                $blockRooms = true;
                $repairRooms = true;
                $actions[] = 'repair_rooms';
            }
        }

        return [
            'text' => $text,
            'deadline' => $deadline,
            'rooms' => $rooms,
            'floors' => $floors,
            'actions' => $actions,
            'move_guests' => $moveGuests,
            'block_rooms' => $blockRooms || in_array('block_rooms', $actions, true),
            'clean_rooms' => $cleanRooms,
            'repair_rooms' => $repairRooms,
        ];
    }

    private function extractDeadline(string $text, HotelClock $clock): ?CarbonImmutable
    {
        // "by 14:30", "before 3pm", "deadline 14:00", "within 60 minutes"
        if (preg_match('/\b(?:by|before|deadline|due)\s+(\d{1,2}:\d{2})\b/i', $text, $m)) {
            return $clock->parse($m[1]);
        }

        if (preg_match('/\b(?:by|before|deadline|due)\s+(\d{1,2})\s*([ap]m)\b/i', $text, $m)) {
            $hour = (int) $m[1];
            $ampm = strtolower($m[2]);
            if ($ampm === 'pm' && $hour < 12) {
                $hour += 12;
            }
            if ($ampm === 'am' && $hour === 12) {
                $hour = 0;
            }

            return $clock->parse(sprintf('%02d:00', $hour));
        }

        if (preg_match('/\bwithin\s+(\d+)\s*(minutes|minute|mins|min|hours|hour|hrs|hr)\b/i', $text, $m)) {
            $amount = (int) $m[1];
            $unit = strtolower($m[2]);
            $minutes = str_starts_with($unit, 'h') ? $amount * 60 : $amount;

            return $clock->now()->addMinutes($minutes);
        }

        if (preg_match('/\b(\d{1,2}:\d{2})\b/', $text, $m)) {
            return $clock->parse($m[1]);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractRooms(string $text): array
    {
        $rooms = [];

        if (preg_match_all('/\broom(?:s)?\s+([0-9]{2,4}(?:\s*(?:,|and|&)\s*[0-9]{2,4})*)/i', $text, $matches)) {
            foreach ($matches[1] as $group) {
                if (preg_match_all('/\d{2,4}/', $group, $nums)) {
                    foreach ($nums[0] as $num) {
                        $rooms[] = $num;
                    }
                }
            }
        }

        // Only accept real hotel rooms: floors 1-4, numbers 01-05.
        if (preg_match_all('/\b([1-4]0[1-5])\b/', $text, $matches)) {
            foreach ($matches[1] as $num) {
                $rooms[] = $num;
            }
        }

        return array_values(array_unique($rooms));
    }

    /**
     * @return list<int>
     */
    private function extractFloors(string $text): array
    {
        $floors = [];

        if (preg_match_all('/\bfloor(?:s)?\s+([0-9]+(?:\s*(?:,|and|&)\s*[0-9]+)*)/i', $text, $matches)) {
            foreach ($matches[1] as $group) {
                if (preg_match_all('/\d+/', $group, $nums)) {
                    foreach ($nums[0] as $num) {
                        $floors[] = (int) $num;
                    }
                }
            }
        }

        return array_values(array_unique($floors));
    }

    /**
     * @param  list<string>  $needles
     */
    private function mentions(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}
