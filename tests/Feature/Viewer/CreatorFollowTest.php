<?php

use App\Models\CreatorProfile;
use App\Models\User;

test('a viewer can follow and unfollow a creator', function () {
    $viewer = User::factory()->viewer()->create();
    $profile = CreatorProfile::factory()->create();

    $this->actingAs($viewer)
        ->postJson("/api/v1/creators/{$profile->ref_code}/follow")
        ->assertOk()
        ->assertJsonPath('following', true)
        ->assertJsonPath('followers_count', 1);

    $this->assertDatabaseHas('creator_follows', [
        'user_id' => $viewer->id,
        'creator_profile_id' => $profile->id,
    ]);

    $this->actingAs($viewer)
        ->deleteJson("/api/v1/creators/{$profile->ref_code}/follow")
        ->assertOk()
        ->assertJsonPath('following', false)
        ->assertJsonPath('followers_count', 0);
});

test('following twice is idempotent', function () {
    $viewer = User::factory()->viewer()->create();
    $profile = CreatorProfile::factory()->create();

    $this->actingAs($viewer)->postJson("/api/v1/creators/{$profile->ref_code}/follow")->assertOk();
    $this->actingAs($viewer)->postJson("/api/v1/creators/{$profile->ref_code}/follow")->assertOk();

    expect($profile->followers()->count())->toBe(1);
});

test('a creator account cannot follow', function () {
    $creator = User::factory()->creator()->create();
    $profile = CreatorProfile::factory()->create();

    $this->actingAs($creator)
        ->postJson("/api/v1/creators/{$profile->ref_code}/follow")
        ->assertForbidden();
});
