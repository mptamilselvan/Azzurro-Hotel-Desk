<?php

namespace App\Console\Commands;

use App\Services\Hotel\HotelRunner;
use Illuminate\Console\Command;

class RunHotelDay extends Command
{
    protected $signature = 'hotel:run
                            {--max-seconds= : Stop after this many real seconds}
                            {--once : Process a single tick and exit}';

    protected $description = 'Run the autonomous hotel manager against the external hotel API';

    public function handle(HotelRunner $runner): int
    {
        $runner->setLogger(fn (string $line) => $this->line($line));

        if ($this->option('once')) {
            try {
                $runner->tick();
                $this->info('Single tick complete.');

                return self::SUCCESS;
            } catch (\Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        $max = $this->option('max-seconds');
        $runner->run($max !== null ? (int) $max : null);

        return self::SUCCESS;
    }
}
