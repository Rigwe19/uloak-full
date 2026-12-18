<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CreatorType;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CreatorProfileResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\StoryResource;
use App\Models\CreatorFollow;
use App\Models\CreatorProfile;
use App\Models\Story;
use App\Models\User;
use App\Services\Billing\PaymentService;
use App\Services\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CreatorController extends Controller
{
    public function __construct(
        protected PaymentService $payments,
        protected PricingService $pricing,
    ) {}

    /**
     * Public creator page: profile, free preview stories and subscription
     * prices per region. Follow/subscribe state is included when signed in.
     */
    public function show(Request $request, string $refCode): JsonResponse
    {
        $profile = CreatorProfile::with('user:id,name')->where('ref_code', $refCode)->firstOrFail();
        $user = $request->user();

        $stories = Story::where('user_id', $profile->user_id)
            ->where('visibility', 'normal')
            ->latest()
            ->take(12)
            ->get();

        return response()->json([
            'data' => new CreatorProfileResource($profile),
            'stories' => StoryResource::collection($stories),
            'is_following' => $user !== null && CreatorFollow::where('user_id', $user->id)->where('creator_profile_id', $profile->id)->exists(),
            'is_subscribed' => $user !== null && $user->activeCreatorSubscription($profile->id) !== null,
            'prices' => $this->pricing->creatorPriceTable($profile),
        ]);
    }

    /**
     * Become a Normal creator (gets a ref link). VIP upgrade is admin-approved.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'creator_type' => ['nullable', 'string', 'in:normal,vip'],
        ]);

        $type = CreatorType::tryFrom($validated['creator_type'] ?? 'normal') ?? CreatorType::Normal;

        $profile = CreatorProfile::firstOrCreate(
            ['user_id' => $user->id],
            [
                'creator_type' => $type,
                'is_approved_vip' => false,
                'subscriptions_enabled' => true,
                'in_platform_pass' => false,
            ],
        );

        if ($profile->wasRecentlyCreated === false && $type === CreatorType::Vip) {
            $profile->update(['creator_type' => $type]);
        }

        return response()->json([
            'data' => new CreatorProfileResource($profile->refresh()->load('user')),
            'message' => 'Creator profile ready — share your page link to earn commission.',
        ], $profile->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * The creator's own subscription settings (price per region, on/off).
     */
    public function updatePricing(Request $request): JsonResponse
    {
        $profile = $request->user()->creatorProfile;

        abort_if($profile === null, 404, 'Create a creator profile first.');

        $validated = $request->validate([
            'subscriptions_enabled' => ['sometimes', 'boolean'],
            'prices' => ['sometimes', 'array'],
            'prices.*.monthly' => ['nullable', 'integer', 'min:100'],
            'prices.*.yearly' => ['nullable', 'integer', 'min:100'],
            'prices.*.vip_monthly' => ['nullable', 'integer', 'min:100'],
            'prices.*.vip_yearly' => ['nullable', 'integer', 'min:100'],
        ]);

        $prices = [];
        foreach (Region::cases() as $region) {
            $row = $validated['prices'][$region->value] ?? [];
            $prices[$region->value] = [
                'monthly' => $row['monthly'] ?? null,
                'yearly' => $row['yearly'] ?? null,
                'vip_monthly' => $row['vip_monthly'] ?? null,
                'vip_yearly' => $row['vip_yearly'] ?? null,
            ];
        }

        $profile->update([
            'subscription_prices' => $prices,
            'subscriptions_enabled' => $validated['subscriptions_enabled'] ?? $profile->subscriptions_enabled,
        ]);

        return response()->json([
            'data' => new CreatorProfileResource($profile->refresh()->load('user')),
            'prices' => $this->pricing->creatorPriceTable($profile),
        ]);
    }

    public function follow(Request $request, string $refCode): JsonResponse
    {
        $profile = $this->profile($refCode);

        CreatorFollow::firstOrCreate([
            'user_id' => $request->user()->id,
            'creator_profile_id' => $profile->id,
        ]);

        return response()->json([
            'following' => true,
            'followers_count' => $profile->followers()->count(),
        ]);
    }

    public function unfollow(Request $request, string $refCode): JsonResponse
    {
        $profile = $this->profile($refCode);

        CreatorFollow::where('user_id', $request->user()->id)
            ->where('creator_profile_id', $profile->id)
            ->delete();

        return response()->json([
            'following' => false,
            'followers_count' => $profile->followers()->count(),
        ]);
    }

    /**
     * Start a subscription checkout scoped to this creator. Prices come from
     * the creator's region table (falling back to platform defaults).
     */
    public function subscribe(Request $request, string $refCode): JsonResponse
    {
        $profile = $this->profile($refCode);

        $validated = $request->validate([
            'region' => ['required', 'string'],
            'tier' => ['required', 'string', 'in:viewer_monthly,viewer_yearly,viewer_vip_monthly,viewer_vip_yearly'],
            'provider' => ['nullable', 'string', 'in:paystack,paypal,stripe'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $existing = $user->activeCreatorSubscription($profile->id);

        if ($existing !== null && $existing->tier->value === $validated['tier']) {
            return response()->json(['message' => 'You already have this subscription.'], 422);
        }

        try {
            $payment = $this->payments->createCheckout($user, null, [
                'region' => $validated['region'],
                'tier' => $validated['tier'],
                'provider' => $validated['provider'] ?? null,
                'creator_profile_id' => $profile->id,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        try {
            $result = $this->payments->initializePayment($payment);

            return response()->json([
                'data' => new PaymentResource($payment->fresh()),
                'authorization_url' => $result['authorization_url'],
                'reference' => $result['reference'],
                'callback_url' => $result['callback_url'] ?? null,
                'cancel_url' => $result['cancel_url'] ?? null,
            ], 201);
        } catch (\Throwable $e) {
            Log::error('Creator subscription checkout init failed', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);
            $payment->update(['status' => PaymentStatus::Failed]);

            return response()->json(['message' => 'Failed to initialize payment.'], 500);
        }
    }

    protected function profile(string $refCode): CreatorProfile
    {
        return CreatorProfile::where('ref_code', $refCode)->firstOrFail();
    }
}
