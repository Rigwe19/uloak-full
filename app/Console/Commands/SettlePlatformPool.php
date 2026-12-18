<?php

namespace App\Console\Commands;

use App\Services\Platform\PlatformPoolService;
use Illuminate\Console\Command;

class SettlePlatformPool extends Command
{
    protected $signature = 'platform:settle-pool {--period= : Month in YYYY-MM (defaults to last month)} {--force : Re-settle an existing period}';

    protected $description = 'Split capped platform-pass revenue into creator pool payouts';

    public function handle(PlatformPoolService $pool): int
    {
        $period = $this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m');
        [$start, $end] = $pool->periodFor($period);

        $result = $pool->settle($start, $end, (bool) $this->option('force'));

        if (! ($result['settled'] ?? false)) {
            $this->warn("Nothing settled for {$period}: ".($result['reason'] ?? 'unknown'));

            return self::SUCCESS;
        }

        $this->info("Settled {$period}: pool {$result['pool']}, allocated {$result['allocated']}, platform remainder {$result['remainder']}.");

        return self::SUCCESS;
    }
}
