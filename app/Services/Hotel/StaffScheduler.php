<?php

namespace App\Services\Hotel;

use Carbon\CarbonImmutable;

/**
 * Tracks finite staff capacity in hotel time.
 */
class StaffScheduler
{
    /** @var list<CarbonImmutable>|null */
    private ?array $freeAt = null;

    public function __construct(
        private readonly HotelClock $clock,
        private readonly int $workers,
    ) {}

    public function availableNow(): bool
    {
        $this->boot();
        $now = $this->clock->now();

        foreach ($this->freeAt as $freeAt) {
            if ($freeAt->lessThanOrEqualTo($now)) {
                return true;
            }
        }

        return false;
    }

    public function busyCount(): int
    {
        $this->boot();
        $now = $this->clock->now();
        $busy = 0;

        foreach ($this->freeAt as $freeAt) {
            if ($freeAt->greaterThan($now)) {
                $busy++;
            }
        }

        return $busy;
    }

    /**
     * Reserve the soonest free worker for $minutes of hotel time.
     */
    public function reserve(int $minutes): ?CarbonImmutable
    {
        $this->boot();

        if ($minutes < 1 || $this->freeAt === []) {
            return null;
        }

        $now = $this->clock->now();
        $bestIndex = null;
        $bestFree = null;

        foreach ($this->freeAt as $index => $freeAt) {
            if ($freeAt->greaterThan($now)) {
                continue;
            }

            if ($bestFree === null || $freeAt->lessThan($bestFree)) {
                $bestIndex = $index;
                $bestFree = $freeAt;
            }
        }

        if ($bestIndex === null) {
            return null;
        }

        $doneAt = $now->addMinutes($minutes);
        $this->freeAt[$bestIndex] = $doneAt;

        return $doneAt;
    }

    /**
     * Align local busy tracking with live cleaner_inside counts from the API.
     */
    public function syncBusyFromLive(int $busyWorkers, int $jobMinutes): void
    {
        $this->boot();
        $now = $this->clock->now();
        $busyWorkers = max(0, min($this->workers, $busyWorkers));

        // Mark the first N workers busy if live state says they are inside rooms.
        for ($i = 0; $i < $this->workers; $i++) {
            if ($i < $busyWorkers) {
                if ($this->freeAt[$i]->lessThanOrEqualTo($now)) {
                    $this->freeAt[$i] = $now->addMinutes(max(1, $jobMinutes));
                }
            } else {
                $this->freeAt[$i] = $now;
            }
        }
    }

    private function boot(): void
    {
        if ($this->freeAt !== null) {
            return;
        }

        $start = $this->clock->now();
        $this->freeAt = [];
        for ($i = 0; $i < $this->workers; $i++) {
            $this->freeAt[] = $start;
        }
    }
}
