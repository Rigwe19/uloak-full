<?php

namespace App\Console\Commands;

use App\Services\Platform\PlatformPoolService;
use Illuminate\Console\Command;

class AggregateCreatorWatchStats extends Command
{
    protected $signature = 'platform:watch-stats {--period= : Month in YYYY-MM (defaults to last month)}';

    protected $description = 'Aggregate platform-pass watch time per creator for the pool settlement';

    public function handle(PlatformPoolService $pool): int
    {
        $period = $this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m');
        [$start, $end] = $pool->periodFor($period);

        $count = $pool->aggregateWatchStats($start, $end);

        $this->info("Aggregated watch stats for {$count} creator(s) between {$start->toDateString()} and {$end->toDateString()}.");

        return self::SUCCESS;
    }
}
