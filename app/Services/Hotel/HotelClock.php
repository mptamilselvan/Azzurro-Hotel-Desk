<?php

namespace App\Services\Hotel;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Tracks hotel time from event timestamps.
 */
class HotelClock
{
    private ?CarbonImmutable $now = null;

    public function advanceTo(DateTimeInterface|string|null $when): void
    {
        if ($when === null || $when === '') {
            return;
        }

        $parsed = $this->parse($when);
        if ($this->now === null || $parsed->greaterThan($this->now)) {
            $this->now = $parsed;
        }
    }

    public function now(): CarbonImmutable
    {
        return $this->now ?? CarbonImmutable::now('UTC');
    }

    public function hasTime(): bool
    {
        return $this->now !== null;
    }

    public function parse(DateTimeInterface|string $when): CarbonImmutable
    {
        if ($when instanceof DateTimeInterface) {
            return CarbonImmutable::instance($when)->utc();
        }

        // Hotel times may be "HH:MM", "Day N HH:MM", ISO, or unix minutes.
        if (is_numeric($when)) {
            return CarbonImmutable::createFromTimestamp((int) $when, 'UTC');
        }

        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($when), $m)) {
            $base = $this->now?->startOfDay() ?? CarbonImmutable::today('UTC');

            return $base->setTime((int) $m[1], (int) $m[2]);
        }

        return CarbonImmutable::parse($when, 'UTC');
    }

    public function addMinutes(int $minutes): CarbonImmutable
    {
        return $this->now()->addMinutes($minutes);
    }
}
