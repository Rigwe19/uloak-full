<?php

use App\Enums\SubscriptionTier;
use App\Models\CreatorProfile;
use App\Models\PlatformPassSelection;
use App\Models\Story;
use App\Models\Subscription;
use App\Models\User;

function watchCreator(): array
{
    $user = User::factory()->creator()->create();
    $profile = CreatorProfile::factory()->create([
        'user_id' => $user->id,
        'in_platform_pass' => true,
    ]);

    return [$user, $profile];
}

test('free stories are watchable without any subscription', function () {
    $viewer = User::factory()->viewer()->create();
    Story::factory()->create(['visibility' => 'normal', 'file_url' => 'https://cdn.test/free.mp4']);

    $response = $this->actingAs($viewer)->getJson('/api/v1/watch');

    $response->assertOk()
        ->assertJsonPath('data.0.locked', false)
        ->assertJsonPath('data.0.can_watch', true);

    expect($response->json('data.0.file_url'))->not->toBeNull();
});

test('paid stories are locked without a subscription', function () {
    [$creator, $profile] = watchCreator();
    Story::factory()->create([
        'user_id' => $creator->id,
        'visibility' => 'paid',
        'file_url' => 'https://cdn.test/paid.mp4',
    ]);
    $viewer = User::factory()->viewer()->create();

    $response = $this->actingAs($viewer)->getJson('/api/v1/watch');

    $response->assertOk()
        ->assertJsonPath('data.0.locked', true)
        ->assertJsonPath('data.0.can_watch', false)
        ->assertJsonPath('data.0.creator.id', $profile->id);

    expect($response->json('data.0.file_url'))->toBeNull();
});

test('a direct creator subscription unlocks that creator paid stories', function () {
    [$creator, $profile] = watchCreator();
    $story = Story::factory()->create(['user_id' => $creator->id, 'visibility' => 'paid']);
    $viewer = User::factory()->viewer()->create();

    Subscription::factory()->create([
        'user_id' => $viewer->id,
        'creator_profile_id' => $profile->id,
        'tier' => SubscriptionTier::ViewerMonthly,
        'status' => 'active',
        'current_period_end' => now()->addMonth(),
    ]);

    expect($viewer->canWatchStory($story->fresh()))->toBeTrue();

    $this->actingAs($viewer)->getJson('/api/v1/watch')
        ->assertJsonPath('data.0.locked', false);
});

test('a platform pass unlocks only slotted creators', function () {
    [$creator, $profile] = watchCreator();
    $story = Story::factory()->create(['user_id' => $creator->id, 'visibility' => 'paid']);
    $viewer = User::factory()->viewer()->create();

    Subscription::factory()->create([
        'user_id' => $viewer->id,
        'creator_profile_id' => null,
        'tier' => SubscriptionTier::ViewerMonthly,
        'status' => 'active',
        'current_period_end' => now()->addMonth(),
    ]);

    expect($viewer->canWatchStory($story->fresh()))->toBeFalse();

    PlatformPassSelection::create([
        'user_id' => $viewer->id,
        'creator_profile_id' => $profile->id,
        'period_start' => now(),
        'period_end' => now()->addMonth(),
    ]);

    expect($viewer->fresh()->canWatchStory($story->fresh()))->toBeTrue();
});

test('vip stories need the vip level', function () {
    [$creator, $profile] = watchCreator();
    $story = Story::factory()->create(['user_id' => $creator->id, 'visibility' => 'vip']);
    $viewer = User::factory()->viewer()->create();

    Subscription::factory()->create([
        'user_id' => $viewer->id,
        'creator_profile_id' => $profile->id,
        'tier' => SubscriptionTier::ViewerMonthly,
        'status' => 'active',
        'current_period_end' => now()->addMonth(),
    ]);
    expect($viewer->canWatchStory($story->fresh()))->toBeFalse();

    Subscription::factory()->create([
        'user_id' => $viewer->id,
        'creator_profile_id' => $profile->id,
        'tier' => SubscriptionTier::ViewerVipMonthly,
        'status' => 'active',
        'current_period_end' => now()->addMonth(),
    ]);
    expect($viewer->fresh()->canWatchStory($story->fresh()))->toBeTrue();
});

test('the pass slot list is capped by config', function () {
    config(['pricing.platform_pass.creator_slots' => 2]);

    $viewer = User::factory()->viewer()->create();
    $profiles = CreatorProfile::factory()->count(3)->create(['in_platform_pass' => true]);

    $this->actingAs($viewer)
        ->postJson('/api/v1/platform-pass/slots', [
            'creator_profile_ids' => $profiles->pluck('id')->all(),
        ])
        ->assertUnprocessable();

    $this->actingAs($viewer)
        ->postJson('/api/v1/platform-pass/slots', [
            'creator_profile_ids' => $profiles->take(2)->pluck('id')->all(),
        ])
        ->assertOk()
        ->assertJsonCount(2, 'slots');
});

test('a creator cannot use the pass', function () {
    $creator = User::factory()->creator()->create();

    $this->actingAs($creator)->getJson('/api/v1/platform-pass')->assertForbidden();
});
