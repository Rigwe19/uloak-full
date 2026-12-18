<?php

use App\Enums\SubscriptionTier;
use App\Models\CreatorProfile;
use App\Models\Payment;
use App\Models\PlatformPoolPayout;
use App\Models\Story;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Platform\PlatformPoolService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->pool = app(PlatformPoolService::class);
    $this->start = now()->startOfMonth();
    $this->end = now()->startOfMonth()->addMonth();
});

/**
 * A viewer with an active platform pass.
 */
function platformPassHolder(): User
{
    $user = User::factory()->viewer()->create();

    Subscription::factory()->create([
        'user_id' => $user->id,
        'creator_profile_id' => null,
        'tier' => SubscriptionTier::ViewerMonthly,
        'status' => 'active',
        'current_period_start' => now()->startOfMonth(),
        'current_period_end' => now()->addMonth(),
    ]);

    return $user;
}

/**
 * A pass-eligible creator whose story was watched $watchSeconds by each viewer.
 *
 * @param  array<int, int>  $viewerIds
 */
function watchedCreator(int $watchSeconds, array $viewerIds): CreatorProfile
{
    $creator = User::factory()->creator()->create();
    $profile = CreatorProfile::factory()->create([
        'user_id' => $creator->id,
        'in_platform_pass' => true,
    ]);
    $story = Story::factory()->create(['user_id' => $creator->id]);

    foreach ($viewerIds as $viewerId) {
        DB::table('media_views')->insert([
            'story_id' => $story->id,
            'user_id' => $viewerId,
            'watch_time' => $watchSeconds,
            'completed' => false,
            'created_at' => now()->startOfMonth()->addDay(),
            'updated_at' => now()->startOfMonth()->addDay(),
        ]);
    }

    return $profile;
}

/**
 * One successful platform pass payment (NGN 200_000 minor = USD 130 minor).
 */
function platformPassPayment(User $viewer): Payment
{
    $subscription = Subscription::where('user_id', $viewer->id)->firstOrFail();

    return Payment::factory()->successful()->create([
        'user_id' => $viewer->id,
        'room_id' => null,
        'tier' => 'viewer_monthly',
        'amount' => 200_000,
        'currency' => 'NGN',
        'subscription_id' => $subscription->id,
        'paid_at' => now()->startOfMonth()->addDay(),
    ]);
}

test('watch stats aggregate pass-holder time per creator', function () {
    $viewer = platformPassHolder();
    $profile = watchedCreator(120, [$viewer->id]);

    $count = $this->pool->aggregateWatchStats($this->start, $this->end);

    expect($count)->toBe(1);
    $this->assertDatabaseHas('creator_watch_stats', [
        'creator_profile_id' => $profile->id,
        'watch_seconds' => 120,
        'unique_viewers' => 1,
    ]);
});

test('the pool is capped and split by watch time', function () {
    $viewer = platformPassHolder();
    platformPassPayment($viewer);

    // Pool = 40% of USD 130 minor = 52 minor.
    $big = watchedCreator(300, [$viewer->id]);
    $small = watchedCreator(100, [$viewer->id]);

    $this->pool->aggregateWatchStats($this->start, $this->end);
    $result = $this->pool->settle($this->start, $this->end);

    expect($result['settled'])->toBeTrue()
        ->and($result['pool'])->toBe(52)
        ->and($result['allocated'] + $result['remainder'])->toBe(52);

    $bigPayout = PlatformPoolPayout::where('creator_profile_id', $big->id)->first();
    $smallPayout = PlatformPoolPayout::where('creator_profile_id', $small->id)->first();

    // 300s vs 100s → 75% / 25% of the pool.
    expect($bigPayout->share_pct)->toBe(75.0)
        ->and($smallPayout->share_pct)->toBe(25.0)
        ->and($bigPayout->amount_minor)->toBeGreaterThan($smallPayout->amount_minor)
        ->and($bigPayout->amount_minor + $smallPayout->amount_minor + $result['remainder'])->toBe(52);
});

test('settling the same period twice is skipped unless forced', function () {
    $viewer = platformPassHolder();
    platformPassPayment($viewer);
    watchedCreator(60, [$viewer->id]);

    $this->pool->aggregateWatchStats($this->start, $this->end);
    $this->pool->settle($this->start, $this->end);

    expect($this->pool->settle($this->start, $this->end)['reason'])->toBe('already_settled');
    expect($this->pool->settle($this->start, $this->end, force: true)['settled'])->toBeTrue();
});

test('payouts never exceed the pool even for heavy viewers', function () {
    $viewer = platformPassHolder();
    platformPassPayment($viewer);
    watchedCreator(100_000, [$viewer->id]);

    $this->pool->aggregateWatchStats($this->start, $this->end);
    $result = $this->pool->settle($this->start, $this->end);

    expect(PlatformPoolPayout::sum('amount_minor'))->toBeLessThanOrEqual($result['pool']);
});
