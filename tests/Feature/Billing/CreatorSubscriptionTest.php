<?php

use App\Enums\PaymentStatus;
use App\Enums\Region;
use App\Enums\SubscriptionTier;
use App\Models\CreatorProfile;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Billing\Gateways\PaystackGateway;
use App\Services\Billing\PaymentService;
use App\Services\PricingService;

beforeEach(function () {
    $this->viewer = User::factory()->viewer()->create();
    $this->payments = app(PaymentService::class);
    $this->pricing = app(PricingService::class);
});

test('a creator price overrides the platform default by region', function () {
    $profile = CreatorProfile::factory()->create([
        'subscription_prices' => [
            'nigeria' => ['monthly' => 500_000],
            'uk' => ['monthly' => 1_000],
        ],
    ]);

    expect($this->pricing->creatorCheckoutPrice($profile, Region::Nigeria, SubscriptionTier::ViewerMonthly))
        ->toBe(['amount' => 500_000, 'currency' => 'NGN'])
        ->and($this->pricing->creatorCheckoutPrice($profile, Region::Uk, SubscriptionTier::ViewerMonthly))
        ->toBe(['amount' => 1_000, 'currency' => 'GBP'])
        // No override for yearly: platform default applies.
        ->and($this->pricing->creatorCheckoutPrice($profile, Region::Nigeria, SubscriptionTier::ViewerYearly)['amount'])
        ->toBe(2_000_000);
});

test('creator checkout is scoped to the creator', function () {
    $profile = CreatorProfile::factory()->create();

    $payment = $this->payments->createCheckout($this->viewer, null, [
        'region' => 'nigeria',
        'tier' => 'viewer_monthly',
        'creator_profile_id' => $profile->id,
    ]);

    expect($payment->creator_subscription_profile_id)->toBe($profile->id)
        ->and($payment->creator_profile_id)->toBe($profile->id);
});

test('a ref-attributed platform pass is not scoped to the creator', function () {
    $profile = CreatorProfile::factory()->create(['ref_code' => 'PLATFORMREF']);

    $payment = $this->payments->createCheckout($this->viewer, null, [
        'region' => 'nigeria',
        'tier' => 'viewer_monthly',
        'ref_code' => 'PLATFORMREF',
    ]);

    expect($payment->creator_profile_id)->toBe($profile->id)
        ->and($payment->creator_subscription_profile_id)->toBeNull();
});

test('activating a creator checkout creates a creator subscription and earning', function () {
    $profile = CreatorProfile::factory()->create();

    $payment = Payment::factory()->create([
        'user_id' => $this->viewer->id,
        'room_id' => null,
        'tier' => 'viewer_monthly',
        'amount' => 500_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
        'status' => PaymentStatus::Pending,
        'creator_profile_id' => $profile->id,
        'creator_subscription_profile_id' => $profile->id,
    ]);

    $mock = Mockery::mock(PaymentGatewayInterface::class);
    $mock->shouldReceive('verify')->andReturn([
        'verified' => true,
        'amount' => 500_000,
        'currency' => 'NGN',
        'status' => 'success',
    ]);
    $this->app->instance(PaystackGateway::class, $mock);

    $result = $this->payments->verifyAndActivate($payment);

    expect($result->status)->toBe(PaymentStatus::Successful);

    $this->assertDatabaseHas('subscriptions', [
        'id' => $result->subscription_id,
        'user_id' => $this->viewer->id,
        'creator_profile_id' => $profile->id,
        'tier' => SubscriptionTier::ViewerMonthly->value,
    ]);

    // Normal split 70% of 500_000 = 350_000
    $this->assertDatabaseHas('creator_earnings', [
        'payment_id' => $payment->id,
        'creator_profile_id' => $profile->id,
        'amount_minor' => 350_000,
    ]);

    expect($this->viewer->fresh()->activeCreatorSubscription($profile->id))->not->toBeNull();
});

test('a ref-attributed platform pass activates as a platform subscription', function () {
    $profile = CreatorProfile::factory()->create();

    $payment = Payment::factory()->create([
        'user_id' => $this->viewer->id,
        'room_id' => null,
        'tier' => 'viewer_monthly',
        'amount' => 200_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
        'status' => PaymentStatus::Pending,
        'creator_profile_id' => $profile->id,
        'creator_subscription_profile_id' => null,
    ]);

    $mock = Mockery::mock(PaymentGatewayInterface::class);
    $mock->shouldReceive('verify')->andReturn([
        'verified' => true,
        'amount' => 200_000,
        'currency' => 'NGN',
        'status' => 'success',
    ]);
    $this->app->instance(PaystackGateway::class, $mock);

    $result = $this->payments->verifyAndActivate($payment);

    $subscription = Subscription::find($result->subscription_id);
    expect($subscription->creator_profile_id)->toBeNull()
        ->and($subscription->referred_creator_profile_id)->toBe($profile->id)
        ->and($subscription->isPlatformPass())->toBeTrue();
});

test('a creator can save subscription prices on the web', function () {
    $creator = User::factory()->creator()->create();
    CreatorProfile::factory()->create(['user_id' => $creator->id]);

    $this->actingAs($creator)->get('/creator/settings')->assertOk();

    $this->actingAs($creator)->post('/creator/settings', [
        'subscriptions_enabled' => true,
        'prices' => ['nigeria' => ['monthly' => 300_000, 'vip_monthly' => 450_000]],
    ])->assertRedirect();

    $profile = CreatorProfile::where('user_id', $creator->id)->first();
    expect($profile->subscription_prices['nigeria']['monthly'])->toBe(300_000)
        ->and($profile->subscription_prices['nigeria']['vip_monthly'])->toBe(450_000)
        ->and($profile->subscriptions_enabled)->toBeTrue();
});

test('a viewer is redirected away from creator settings', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)->get('/creator/settings')->assertRedirect('/watch');
});

test('a viewer can follow a creator on the web', function () {
    $viewer = User::factory()->viewer()->create();
    $profile = CreatorProfile::factory()->create();

    $this->actingAs($viewer)
        ->post("/creators/{$profile->ref_code}/follow")
        ->assertRedirect();

    $this->assertDatabaseHas('creator_follows', [
        'user_id' => $viewer->id,
        'creator_profile_id' => $profile->id,
    ]);
});
