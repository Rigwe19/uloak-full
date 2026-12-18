<?php

namespace App\Services\Platform;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionTier;
use App\Models\CreatorWatchStat;
use App\Models\Payment;
use App\Models\PlatformPoolPayout;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class PlatformPoolService
{
    /**
     * Aggregate pass-holder watch time per creator for a period.
     * Source of truth is the existing media_views table (watch_time seconds).
     *
     * @return int number of creators with stats
     */
    public function aggregateWatchStats(CarbonInterface $start, CarbonInterface $end): int
    {
        $passUserIds = Subscription::query()
            ->whereNull('creator_profile_id')
            ->where('status', SubscriptionStatus::Active->value)
            ->whereIn('tier', SubscriptionTier::viewerValues())
            ->where('current_period_start', '<', $end)
            ->where('current_period_end', '>', $start)
            ->select('user_id')
            ->distinct();

        $rows = DB::table('media_views')
            ->join('stories', 'stories.id', '=', 'media_views.story_id')
            ->join('creator_profiles', 'creator_profiles.user_id', '=', 'stories.user_id')
            ->whereIn('media_views.user_id', $passUserIds)
            ->whereBetween('media_views.created_at', [$start, $end])
            ->where('creator_profiles.in_platform_pass', true)
            ->groupBy('creator_profiles.id')
            ->selectRaw('creator_profiles.id as creator_profile_id, SUM(media_views.watch_time) as watch_seconds, COUNT(DISTINCT media_views.user_id) as unique_viewers')
            ->get();

        foreach ($rows as $row) {
            CreatorWatchStat::updateOrCreate(
                [
                    'creator_profile_id' => $row->creator_profile_id,
                    'period_start' => $start,
                ],
                [
                    'period_end' => $end,
                    'watch_seconds' => (int) $row->watch_seconds,
                    'unique_viewers' => (int) $row->unique_viewers,
                ],
            );
        }

        return $rows->count();
    }

    /**
     * Platform pass revenue for the period, converted into the pool's base
     * currency using the configured FX table.
     */
    public function revenueInBaseCurrency(CarbonInterface $start, CarbonInterface $end): int
    {
        $rates = config('pricing.fx_to_usd', []);
        $platformSubscriptionIds = Subscription::query()->whereNull('creator_profile_id')->select('id');

        return Payment::query()
            ->where('status', PaymentStatus::Successful->value)
            ->whereBetween('paid_at', [$start, $end])
            ->whereIn('tier', SubscriptionTier::viewerValues())
            ->whereIn('subscription_id', $platformSubscriptionIds)
            ->get(['amount', 'currency'])
            ->sum(fn (Payment $payment) => (int) round($payment->amount * ($rates[$payment->currency] ?? 0)));
    }

    /**
     * Settle one period: pool = revenue × pool share, split by watch time.
     * The sum of payouts never exceeds the pool; rounding rests with the
     * platform. Idempotent per period unless forced.
     *
     * @return array<string, mixed>
     */
    public function settle(CarbonInterface $start, CarbonInterface $end, bool $force = false): array
    {
        if (! $force && PlatformPoolPayout::where('period_start', $start)->exists()) {
            return ['settled' => false, 'reason' => 'already_settled'];
        }

        $revenue = $this->revenueInBaseCurrency($start, $end);
        $poolPct = (float) config('pricing.platform_pass.creator_pool_pct', 40);
        $pool = (int) floor($revenue * $poolPct / 100);

        $stats = CreatorWatchStat::query()
            ->where('period_start', $start)
            ->where('watch_seconds', '>', 0)
            ->orderBy('creator_profile_id')
            ->get();

        $totalSeconds = (int) $stats->sum('watch_seconds');

        if ($pool <= 0 || $totalSeconds <= 0) {
            return ['settled' => false, 'pool' => $pool, 'reason' => 'nothing_to_settle'];
        }

        if ($force) {
            PlatformPoolPayout::where('period_start', $start)->delete();
        }

        $currency = (string) config('pricing.platform_pass.base_currency', 'USD');
        $allocated = 0;

        foreach ($stats as $stat) {
            $share = $stat->watch_seconds / $totalSeconds;
            $amount = (int) floor($pool * $share);
            $allocated += $amount;

            PlatformPoolPayout::create([
                'creator_profile_id' => $stat->creator_profile_id,
                'period_start' => $start,
                'period_end' => $end,
                'watch_seconds' => $stat->watch_seconds,
                'share_pct' => round($share * 100, 4),
                'amount_minor' => $amount,
                'currency' => $currency,
                'status' => 'pending',
            ]);
        }

        return [
            'settled' => true,
            'pool' => $pool,
            'allocated' => $allocated,
            'remainder' => $pool - $allocated,
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function periodFor(string $month): array
    {
        $start = CarbonImmutable::parse($month.'-01')->startOfMonth();

        return [$start, $start->addMonth()];
    }
}
