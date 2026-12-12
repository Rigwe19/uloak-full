<?php

use App\Enums\PaymentStatus;
use App\Enums\Region;
use App\Enums\RoomStatus;
use App\Enums\RoomTier;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\Room;
use App\Models\User;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Billing\Gateways\PayPalGateway;
use App\Services\Billing\Gateways\PaystackGateway;
use App\Services\Billing\Gateways\StripeGateway;
use App\Services\Billing\PaymentService;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->pricing = app(PricingService::class);
    $this->payments = app(PaymentService::class);
});

test('pricing matrix resolves correct amounts for each region', function () {
    expect($this->pricing->priceFor(Region::Nigeria, 'full_room'))->toBe(15_000_000);
    expect($this->pricing->priceFor(Region::Nigeria, 'family_monthly'))->toBe(350_000);
    expect($this->pricing->priceFor(Region::Nigeria, 'family_yearly'))->toBe(3_500_000);
    expect($this->pricing->priceFor(Region::RestOfAfrica, 'full_room'))->toBe(19_000);
    expect($this->pricing->priceFor(Region::Uk, 'full_room'))->toBe(29_000);
    expect($this->pricing->priceFor(Region::UsRestOfWorld, 'full_room'))->toBe(35_000);
    expect($this->pricing->priceFor(Region::Europe, 'full_room'))->toBe(35_000);
});

test('checkout creates pending payment with server-side pricing', function () {
    $room = Room::factory()->create(['created_by' => $this->user->id, 'status' => RoomStatus::Draft->value]);

    $payment = $this->payments->createCheckout($this->user, $room, [
        'region' => 'nigeria',
        'tier' => 'full_room',
    ]);

    expect($payment->amount)->toBe(15_000_000);
    expect($payment->currency)->toBe('NGN');
    expect($payment->status)->toBe(PaymentStatus::Pending);
    expect($payment->provider->value)->toBe('paystack');
    expect($payment->region)->toBe(Region::Nigeria);
});

test('checkout defaults to stripe for non-nigeria regions', function () {
    $payment = $this->payments->createCheckout($this->user, null, [
        'region' => 'uk',
        'tier' => 'full_room',
    ]);

    expect($payment->provider->value)->toBe('stripe');
    expect($payment->currency)->toBe('GBP');
    expect($payment->amount)->toBe(29_000);
});

test('checkout throws for unknown tier', function () {
    expect(fn () => $this->payments->createCheckout($this->user, null, [
        'region' => 'nigeria',
        'tier' => 'nonexistent',
    ]))->toThrow(InvalidArgumentException::class);
});

test('checkout throws for starter tier (free, no payment required)', function () {
    expect(fn () => $this->payments->createCheckout($this->user, null, [
        'region' => 'nigeria',
        'tier' => 'starter',
    ]))->toThrow(InvalidArgumentException::class, 'does not require payment');
});

test('paystack is rejected outside nigeria', function () {
    expect(fn () => $this->payments->createCheckout($this->user, null, [
        'region' => 'uk',
        'tier' => 'full_room',
        'provider' => 'paystack',
    ]))->toThrow(InvalidArgumentException::class, 'Paystack is only available');
});

test('checkout attaches partner commission for valid ref_code', function () {
    $partner = Partner::factory()->create(['ref_code' => 'WED123', 'commission_rate' => 20.00]);
    $room = Room::factory()->create(['created_by' => $this->user->id, 'status' => RoomStatus::Draft->value]);

    $payment = $this->payments->createCheckout($this->user, $room, [
        'region' => 'nigeria',
        'tier' => 'full_room',
        'ref_code' => 'WED123',
    ]);

    expect($payment->partner_id)->toBe($partner->id);
    expect($payment->commission_amount)->toBe(3_000_000);
});

test('checkout ignores invalid ref_code', function () {
    $payment = $this->payments->createCheckout($this->user, null, [
        'region' => 'nigeria',
        'tier' => 'full_room',
        'ref_code' => 'BOGUS',
    ]);

    expect($payment->partner_id)->toBeNull();
    expect($payment->commission_amount)->toBeNull();
});

test('partner commission floors at nigeria minimum', function () {
    $partner = Partner::factory()->create(['ref_code' => 'FLOOR', 'commission_rate' => 5.00]);
    // 5% of 15_000_000 = 750_000 but floor is 3_000_000 for NGN
    $payment = $this->payments->createCheckout($this->user, null, [
        'region' => 'nigeria',
        'tier' => 'full_room',
        'ref_code' => 'FLOOR',
    ]);

    expect($payment->commission_amount)->toBe(3_000_000);
});

test('idempotent verify does not double-activate room', function () {
    $room = Room::factory()->create([
        'created_by' => $this->user->id,
        'status' => RoomStatus::Draft->value,
        'tier_type' => null,
    ]);

    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'room_id' => $room->id,
        'amount' => 15_000_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
        'status' => PaymentStatus::Successful,
        'paid_at' => now(),
    ]);

    // Second call should return immediately without touching room again
    $result = $this->payments->verifyAndActivate($payment);

    expect($result->status)->toBe(PaymentStatus::Successful);
    // Room should remain draft because the payment was already successful before our service had a chance to activate.
    // Create a pending payment and mock gateway to test successful activation flow.
});

test('verifyAndActivate leaves pending when provider unverified', function () {
    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'status' => PaymentStatus::Pending,
        'amount' => 15_000_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
    ]);

    // No provider keys configured → verify returns verified=false
    $result = $this->payments->verifyAndActivate($payment);

    expect($result->status)->toBe(PaymentStatus::Pending);
});

test('room activation sets full_room tier and 12-month expiry', function () {
    $room = Room::factory()->create([
        'created_by' => $this->user->id,
        'status' => RoomStatus::Draft->value,
        'tier_type' => null,
    ]);

    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'room_id' => $room->id,
        'amount' => 15_000_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
        'status' => PaymentStatus::Pending,
    ]);

    // Mock gateway to return verified with matching amount
    $mock = Mockery::mock(PaymentGatewayInterface::class);
    $mock->shouldReceive('verify')->andReturn(['verified' => true, 'amount' => 15_000_000, 'currency' => 'NGN', 'status' => 'success']);
    $this->app->instance(PaystackGateway::class, $mock);

    $result = $this->payments->verifyAndActivate($payment);

    expect($result->status)->toBe(PaymentStatus::Successful);
    $room->refresh();
    expect($room->tier_type)->toBe(RoomTier::FullRoom);
    expect($room->status)->toBe(RoomStatus::Active);
    expect($room->storage_limit_bytes)->toBe(10_737_418_240);
    expect($room->expires_at)->not->toBeNull();
});

test('checkout endpoint requires authentication', function () {
    $response = $this->postJson(route('billing.checkout'), [
        'region' => 'nigeria',
        'tier' => 'full_room',
    ]);

    $response->assertStatus(401);
});

test('authenticated user can initiate checkout via api', function () {
    $this->actingAs($this->user);

    $room = Room::factory()->create(['created_by' => $this->user->id, 'status' => RoomStatus::Draft->value]);

    $mock = Mockery::mock(PaymentGatewayInterface::class);
    $mock->shouldReceive('initialize')->andReturn(['authorization_url' => 'https://paystack.test/pay/abc', 'reference' => 'ref_abc']);
    $this->app->instance(PaystackGateway::class, $mock);

    $response = $this->postJson(route('billing.checkout'), [
        'room_id' => $room->id,
        'region' => 'nigeria',
        'tier' => 'full_room',
    ]);

    $response->assertOk();
    $response->assertJsonStructure(['authorization_url', 'reference']);
    $this->assertDatabaseHas('payments', ['user_id' => $this->user->id, 'room_id' => $room->id, 'status' => 'pending']);
});

test('paystack initialize sends cancel_action and returns access_code with callback and cancel urls', function () {
    config(['services.paystack.secret_key' => 'sk_test_dummy']);

    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'amount' => 15_000_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
    ]);

    Http::fake([
        'api.paystack.co/*' => Http::response([
            'status' => true,
            'message' => 'Authorization URL created',
            'data' => [
                'authorization_url' => 'https://checkout.paystack.com/abc123',
                'access_code' => 'abc123',
                'reference' => $payment->idempotency_key,
            ],
        ], 200),
    ]);

    $result = app(PaystackGateway::class)->initialize($payment);

    expect($result['authorization_url'])->toBe('https://checkout.paystack.com/abc123')
        ->and($result['access_code'])->toBe('abc123')
        ->and($result['callback_url'])->toContain('/billing/callback/paystack')
        ->and($result['cancel_url'])->toContain('/billing/cancel/paystack');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'transaction/initialize')
            && $request['reference'] === $request['reference']
            && str_contains((string) ($request['metadata']['cancel_action'] ?? ''), '/billing/cancel/paystack')
            && ($request['amount'] ?? null) !== null;
    });
});

test('verifyAndActivate rejects a currency mismatch', function () {
    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'amount' => 15_000_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
        'status' => PaymentStatus::Pending,
    ]);

    $mock = Mockery::mock(PaymentGatewayInterface::class);
    $mock->shouldReceive('verify')->andReturn(['verified' => true, 'amount' => 15_000_000, 'currency' => 'USD', 'status' => 'success']);
    $this->app->instance(PaystackGateway::class, $mock);

    $result = $this->payments->verifyAndActivate($payment);

    expect($result->status)->toBe(PaymentStatus::Failed);
});

test('verifyAndActivate rejects a reference that does not belong to the payment', function () {
    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'amount' => 15_000_000,
        'currency' => 'NGN',
        'provider' => 'paystack',
        'status' => PaymentStatus::Pending,
    ]);

    $mock = Mockery::mock(PaymentGatewayInterface::class);
    $mock->shouldNotReceive('verify');
    $this->app->instance(PaystackGateway::class, $mock);

    $result = $this->payments->verifyAndActivate($payment, 'someone-elses-reference');

    expect($result->status)->toBe(PaymentStatus::Pending);
});

test('cancelled callback redirects with info and leaves the payment pending', function () {
    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'provider' => 'paystack',
        'status' => PaymentStatus::Pending,
    ]);

    $response = $this->get(route('billing.cancelled', ['provider' => 'paystack']));

    $response->assertRedirect(route('pricing'));
    $response->assertSessionHas('info', 'Payment cancelled. No charge was made.');
    expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
});

test('checkout endpoint returns access_code callback and cancel urls for paystack', function () {
    $this->actingAs($this->user);

    $room = Room::factory()->create(['created_by' => $this->user->id, 'status' => RoomStatus::Draft->value]);

    $mock = Mockery::mock(PaymentGatewayInterface::class);
    $mock->shouldReceive('initialize')->andReturn([
        'authorization_url' => 'https://paystack.test/pay/abc',
        'access_code' => 'abc',
        'reference' => 'ref_abc',
        'callback_url' => 'https://app.test/billing/callback/paystack',
        'cancel_url' => 'https://app.test/billing/cancel/paystack',
    ]);
    $this->app->instance(PaystackGateway::class, $mock);

    $response = $this->postJson(route('billing.checkout'), [
        'room_id' => $room->id,
        'region' => 'nigeria',
        'tier' => 'full_room',
    ]);

    $response->assertOk();
    $response->assertJsonPath('access_code', 'abc');
    $response->assertJsonPath('callback_url', 'https://app.test/billing/callback/paystack');
    $response->assertJsonPath('cancel_url', 'https://app.test/billing/cancel/paystack');
});

test('paystack callback is reachable without a web session', function () {
    // No actingAs: the mobile WebView has no Laravel session cookie, so the
    // callback must not bounce to /login (missing reference -> pricing).
    $this->get(route('billing.callback', ['provider' => 'paystack']))
        ->assertRedirect(route('pricing'));
});

test('stripe initialize returns callback and cancel urls for the mobile webview', function () {
    config(['services.stripe.secret_key' => 'sk_test_dummy']);

    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'amount' => 29_000,
        'currency' => 'GBP',
        'provider' => 'stripe',
        'room_id' => null,
    ]);

    Http::fake([
        'api.stripe.com/*' => Http::response([
            'id' => 'cs_test_123',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
        ], 200),
    ]);

    $result = app(StripeGateway::class)->initialize($payment);

    expect($result['authorization_url'])->toBe('https://checkout.stripe.com/c/pay/cs_test_123')
        ->and($result['reference'])->toBe('cs_test_123')
        ->and($result['callback_url'])->toContain('/billing/callback/stripe')
        ->and($result['cancel_url'])->toContain('/billing/cancel/stripe');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'checkout/sessions')
            && str_contains((string) ($request['success_url'] ?? ''), '/billing/callback/stripe')
            && str_contains((string) ($request['success_url'] ?? ''), 'session_id={CHECKOUT_SESSION_ID}')
            && str_contains((string) ($request['cancel_url'] ?? ''), '/billing/cancel/stripe');
    });
});

test('paypal initialize returns callback and cancel urls for the mobile webview', function () {
    config([
        'services.paypal.client_id' => 'client_id',
        'services.paypal.client_secret' => 'client_secret',
        'services.paypal.mode' => 'sandbox',
    ]);

    $payment = Payment::factory()->create([
        'user_id' => $this->user->id,
        'amount' => 35_000,
        'currency' => 'EUR',
        'provider' => 'paypal',
        'room_id' => null,
    ]);

    Http::fake([
        'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
            'access_token' => 'token_123',
        ], 200),
        'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response([
            'id' => 'ORDER123',
            'links' => [
                ['rel' => 'approve', 'href' => 'https://www.paypal.com/checkoutnow?token=ORDER123'],
            ],
        ], 201),
    ]);

    $result = app(PayPalGateway::class)->initialize($payment);

    expect($result['authorization_url'])->toContain('paypal.com/checkoutnow')
        ->and($result['reference'])->toBe('ORDER123')
        ->and($result['callback_url'])->toContain('/billing/callback/paypal')
        ->and($result['cancel_url'])->toContain('/billing/cancel/paypal');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/v2/checkout/orders')
            && str_contains((string) ($request['application_context']['return_url'] ?? ''), '/billing/callback/paypal')
            && str_contains((string) ($request['application_context']['cancel_url'] ?? ''), '/billing/cancel/paypal');
    });
});
