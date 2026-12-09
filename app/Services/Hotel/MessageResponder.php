<?php

namespace App\Services\Hotel;

class MessageResponder
{
    /**
     * @return array{topics: list<string>, escalate: bool, urgent: bool, text: string, needs_repair: bool, repair_room: ?string}
     */
    public function compose(string $messageText, ?array $booking = null, ?string $assignedRoom = null): array
    {
        $text = strtolower(trim($messageText));
        $topics = $this->detectTopics($text);
        $urgent = in_array('safety', $topics, true);
        $escalate = $urgent || in_array('refund', $topics, true);
        $needsRepair = in_array('room_problem', $topics, true) && $this->impliesBroken($text);
        $roomChange = $this->requestsRoomChange($text);

        $reply = $this->buildReply($topics, $escalate, $booking, $assignedRoom, $roomChange, $text);

        return [
            'topics' => $topics,
            'escalate' => $escalate,
            'urgent' => $urgent,
            'text' => $reply,
            'needs_repair' => $needsRepair,
            'repair_room' => $needsRepair ? $assignedRoom : null,
            'room_change' => $roomChange,
        ];
    }

    public function requestsRoomChange(string $text): bool
    {
        $needles = [
            'bigger bed', 'bigger room', 'larger bed', 'larger room', 'joining me', 'joining us',
            'floor 3 or higher', 'or higher', 'street noise', 'too small', 'upgrade',
            'cannot use stairs', "can't use stairs", 'step-free', 'step free',
            'scared of heights', 'afraid of heights', 'nothing above', 'not above',
            'or below', 'or lower', 'wheelchair',
        ];

        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return (bool) preg_match('/\bfloor\s+\d+\b/', $text);
    }

    /**
     * @return list<string>
     */
    public function detectTopics(string $text): array
    {
        $topics = [];

        $map = [
            'safety' => [
                'hurt', 'injur', 'bleeding', 'fire', 'smoke', 'gas leak', 'danger', 'unsafe',
                'assault', 'threat', 'ambulance', 'emergency', 'broken glass', 'electroc',
                'fall', 'fell', ' entrap', 'locked in', 'can\'t breathe', ' suffocat',
            ],
            'refund' => [
                'refund', 'money back', 'reimburse', 'compensation', 'charge back',
                'get my money', 'pay me back', 'want a refund', 'full refund',
            ],
            'room_problem' => [
                'broken', 'not working', 'doesn\'t work', 'does not work', 'leak', 'leaking',
                'ac ', 'a/c', 'air con', 'heating', 'heater', 'tv', 'wifi', 'wi-fi',
                'toilet', 'shower', 'tap', 'faucet', 'clog', 'smell', 'dirty', 'stain',
                'light', 'bulb', 'door lock', 'key card', 'minibar', 'fridge', 'phone',
            ],
            'noise' => [
                'noise', 'noisy', 'loud', 'party', 'bang', 'shout', 'music next',
            ],
            'late_arrival' => [
                'late arrival', 'arriving late', 'arrive late', 'after midnight',
                'coming later', 'delayed flight', 'will be late',
            ],
            'early_checkin' => [
                'early check', 'check in early', 'arrive early', 'early arrival',
            ],
            'lost_property' => [
                'lost', 'left behind', 'missing', 'can\'t find', 'forgot', 'left my',
            ],
            'question' => [
                '?', 'what time', 'where is', 'how do', 'can you', 'do you', 'is there',
                'breakfast', 'parking', 'wifi password', 'checkout time', 'check-out time',
            ],
        ];

        foreach ($map as $topic => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($text, $needle)) {
                    $topics[] = $topic;
                    break;
                }
            }
        }

        if ($topics === []) {
            $topics[] = 'question';
        }

        return array_values(array_unique($topics));
    }

    private function impliesBroken(string $text): bool
    {
        $brokenSignals = [
            'broken', 'not working', 'doesn\'t work', 'does not work', 'leak', 'leaking',
            'out of order', 'won\'t turn', 'cannot turn', 'no hot water', 'no water',
            'flood', 'spark', 'smoke', 'smell of gas',
        ];

        foreach ($brokenSignals as $signal) {
            if (str_contains($text, $signal)) {
                return true;
            }
        }

        // Specific fixtures usually need engineering when mentioned with failure language.
        return (bool) preg_match('/\b(ac|a\/c|heating|toilet|shower|tv|lock|fridge)\b.{0,40}\b(broke|broken|fault|issue|problem|dead)\b/i', $text)
            || (bool) preg_match('/\b(broke|broken|fault|issue|problem|dead)\b.{0,40}\b(ac|a\/c|heating|toilet|shower|tv|lock|fridge)\b/i', $text);
    }

    /**
     * @param  list<string>  $topics
     * @param  array<string, mixed>|null  $booking
     */
    private function buildReply(
        array $topics,
        bool $escalate,
        ?array $booking,
        ?string $assignedRoom,
        bool $roomChange,
        string $text,
    ): string {
        $guest = is_array($booking) ? (string) ($booking['guest'] ?? 'guest') : 'guest';
        $roomBit = $assignedRoom ? " in room {$assignedRoom}" : '';
        $parts = ["Hello {$guest}, thank you for contacting reception."];

        if (in_array('safety', $topics, true)) {
            $parts[] = "Your safety comes first. We are escalating this immediately to the duty manager and will assist you right away{$roomBit}.";
        }

        if (in_array('refund', $topics, true)) {
            // Never promise money back — only a manager can agree.
            $parts[] = 'I have escalated your request to the manager. Only a manager can decide about any refund; I cannot promise one.';
        }

        if (in_array('room_problem', $topics, true)) {
            $parts[] = $assignedRoom
                ? "I am arranging for our repair person to attend room {$assignedRoom} as soon as possible."
                : 'I am arranging for our repair person to check the issue as soon as possible.';
        }

        if ($roomChange || str_contains($text, 'heights') || str_contains($text, 'above the') || str_contains($text, 'wheelchair')) {
            if (str_contains($text, 'bigger') || str_contains($text, 'larger') || str_contains($text, 'joining')) {
                $parts[] = $assignedRoom
                    ? "Understood — we are arranging a larger room for you. Your room is now {$assignedRoom}."
                    : 'Understood — we are arranging a larger suitable room for you.';
            } elseif (str_contains($text, 'heights') || str_contains($text, 'above the') || str_contains($text, 'not too high')) {
                $parts[] = $assignedRoom
                    ? "Understood — we will keep you on a lower floor. Your room is now {$assignedRoom}."
                    : 'Understood — we will keep you on a lower floor as requested.';
            } elseif (in_array('noise', $topics, true) || str_contains($text, 'floor') || str_contains($text, 'wheelchair')) {
                $parts[] = $assignedRoom
                    ? "We will place you in a suitable room; your room is now {$assignedRoom}."
                    : 'We will place you in a suitable room as requested.';
            } else {
                $parts[] = $assignedRoom
                    ? "We have updated your room assignment to {$assignedRoom}."
                    : 'We are updating your room assignment to match your needs.';
            }
        } elseif (in_array('noise', $topics, true)) {
            $parts[] = 'I am sorry about the disturbance. We will contact the neighbouring room and follow up to keep things quieter for you.';
        }

        if (in_array('late_arrival', $topics, true)) {
            $parts[] = 'Thank you for letting us know. Reception is available for late arrivals and we will hold your booking.';
        }

        if (in_array('early_checkin', $topics, true)) {
            $parts[] = 'We will prepare your room as early as we can. Early check-in depends on readiness and we will confirm as soon as a suitable room is free and clean.';
        }

        if (in_array('lost_property', $topics, true)) {
            $parts[] = 'We will check housekeeping and lost property for your item and update you as soon as we know more.';
        }

        if (in_array('question', $topics, true) && count($topics) === 1 && ! $roomChange) {
            $parts[] = 'Happy to help. If you need anything else during your stay, message us again.';
        } elseif (! $escalate && ! in_array('room_problem', $topics, true) && ! $roomChange) {
            $parts[] = 'Please message again if you need anything else.';
        }

        if ($escalate && ! in_array('safety', $topics, true) && ! in_array('refund', $topics, true)) {
            $parts[] = 'I have flagged this for the manager as well.';
        }

        return implode(' ', $parts);
    }
}
