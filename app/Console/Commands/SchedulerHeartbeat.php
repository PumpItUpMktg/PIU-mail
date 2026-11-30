<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Scheduled every 15 minutes; piu:status reads it to prove the scheduler runs. */
class SchedulerHeartbeat extends Command
{
    public const KEY = 'piu:scheduler:last_beat';

    protected $signature = 'piu:scheduler-heartbeat';

    protected $description = 'Record that the Laravel scheduler ran (read by piu:status)';

    public function handle(): int
    {
        Cache::forever(self::KEY, now()->toIso8601String());

        return self::SUCCESS;
    }
}
