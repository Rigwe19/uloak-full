<?php

use App\Enums\UserRole;
use App\Models\User;

test('api registration defaults to a creator account', function () {
    $response = $this->postJson('/api/v1/register', [
        'name' => 'Ada Creator',
        'email' => 'ada@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSuccessful();
    $response->assertJsonPath('data.role', 'creator');
    $response->assertJsonPath('data.is_creator', true);
    $this->assertDatabaseHas('users', ['email' => 'ada@example.com', 'role' => 'creator']);
});

test('api registration can create a viewer account', function () {
    $response = $this->postJson('/api/v1/register', [
        'name' => 'Ada Viewer',
        'email' => 'viewer@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'account_type' => 'viewer',
    ]);

    $response->assertSuccessful();
    $response->assertJsonPath('data.role', 'viewer');
    $response->assertJsonPath('data.is_viewer', true);
    $response->assertJsonPath('data.home_path', '/watch');
    $this->assertDatabaseHas('users', ['email' => 'viewer@example.com', 'role' => 'viewer']);
});

test('api registration rejects an unknown account type', function () {
    $this->postJson('/api/v1/register', [
        'name' => 'Ada',
        'email' => 'ada@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'account_type' => 'admin',
    ])->assertUnprocessable();
});

test('viewers are blocked from creator api surfaces', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)->getJson('/api/v1/rooms')->assertForbidden();
    $this->actingAs($viewer)->postJson('/api/v1/rooms', [])->assertForbidden();
    $this->actingAs($viewer)->getJson('/api/v1/dashboard')->assertForbidden();
    $this->actingAs($viewer)->getJson('/api/v1/events')->assertForbidden();
});

test('creators are blocked from the viewer watch surface', function () {
    $creator = User::factory()->creator()->create();

    $this->actingAs($creator)->getJson('/api/v1/watch')->assertForbidden();
});

test('viewers are redirected from the creator dashboard on the web', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)->get('/dashboard')->assertRedirect('/watch');
});

test('creators are redirected from the watch page on the web', function () {
    $creator = User::factory()->creator()->create();

    $this->actingAs($creator)->get('/watch')->assertRedirect('/dashboard');
});

test('guests can still browse the watch page', function () {
    $this->get('/watch')->assertOk();
});

test('role is exposed as an enum on the model', function () {
    $viewer = User::factory()->viewer()->create();

    expect($viewer->fresh()->role)->toBe(UserRole::Viewer)
        ->and($viewer->fresh()->isViewer())->toBeTrue()
        ->and($viewer->fresh()->homePath())->toBe('/watch');
});
