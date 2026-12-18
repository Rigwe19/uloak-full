<?php

namespace App\Http\Controllers;

use App\Enums\CreatorType;
use App\Models\CreatorFollow;
use App\Models\CreatorProfile;
use App\Models\Story;
use App\Services\Billing\PaymentService;
use App\Services\PricingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class CreatorController extends Controller
{
    public function __construct(
        protected PaymentService $payments,
        protected PricingService $pricing,
    ) {}

    /**
     * Public creator page with free previews, subscription prices and the
     * follow/subscribe state for signed-in viewers.
     */
    public function show(Request $request, string $refCode): Response
    {
        $profile = CreatorProfile::with('user:id,name')
            ->where('ref_code', $refCode)
            ->firstOrFail();

        $user = $request->user();

        $stories = Story::where('user_id', $profile->user_id)
            ->where('visibility', 'normal')
            ->latest()
            ->take(12)
            ->get(['id', 'uuid', 'title', 'visibility', 'created_at']);

        return Inertia::render('creators/show', [
            'title' => ($profile->user?->name ?? 'Creator').' | Ulo of Stories',
            'creator' => [
                'name' => $profile->user?->name,
                'ref_code' => $profile->ref_code,
                'creator_type' => $profile->creator_type->value,
                'is_vip' => $profile->isVip(),
            ],
            'stories' => $stories,
            'isGuest' => $user === null,
            'isOwner' => $user !== null && $user->id === $profile->user_id,
            'isFollowing' => $user?->creatorFollows()->where('creator_profile_id', $profile->id)->exists() ?? false,
            'isSubscribed' => $user?->activeCreatorSubscription($profile->id) !== null,
            'followersCount' => $profile->followers()->count(),
            'subscriptionsEnabled' => $profile->subscriptions_enabled,
            'prices' => $this->pricing->creatorPriceTable($profile),
        ]);
    }

    /**
     * Become a Normal creator (gets a ref link). VIP upgrade is admin-approved.
     */
    public function store(Request $request): RedirectResponse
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

        return redirect()->back()->with('success', 'Creator profile ready — share your page link to earn commission.');
    }

    /**
     * The creator's own subscription settings.
     */
    public function settings(Request $request): Response
    {
        $profile = $request->user()->creatorProfile;

        abort_if($profile === null, 404, 'Create a creator profile first.');

        return Inertia::render('creators/settings', [
            'title' => 'Creator settings | Ulo of Stories',
            'profile' => [
                'ref_code' => $profile->ref_code,
                'creator_type' => $profile->creator_type->value,
                'is_vip' => $profile->isVip(),
                'subscriptions_enabled' => (bool) $profile->subscriptions_enabled,
                'in_platform_pass' => (bool) $profile->in_platform_pass,
            ],
            'prices' => $profile->subscription_prices ?? [],
            'defaults' => $this->pricing->creatorPriceTable($profile),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $profile = $request->user()->creatorProfile;

        abort_if($profile === null, 404, 'Create a creator profile first.');

        $validated = $request->validate([
            'subscriptions_enabled' => ['boolean'],
            'prices' => ['sometimes', 'array'],
            'prices.*.monthly' => ['nullable', 'integer', 'min:100'],
            'prices.*.yearly' => ['nullable', 'integer', 'min:100'],
            'prices.*.vip_monthly' => ['nullable', 'integer', 'min:100'],
            'prices.*.vip_yearly' => ['nullable', 'integer', 'min:100'],
        ]);

        $prices = [];
        foreach ($validated['prices'] ?? [] as $region => $row) {
            $prices[$region] = [
                'monthly' => $row['monthly'] ?? null,
                'yearly' => $row['yearly'] ?? null,
                'vip_monthly' => $row['vip_monthly'] ?? null,
                'vip_yearly' => $row['vip_yearly'] ?? null,
            ];
        }

        $profile->update([
            'subscriptions_enabled' => $validated['subscriptions_enabled'] ?? $profile->subscriptions_enabled,
            'subscription_prices' => $prices,
        ]);

        return back()->with('success', 'Subscription settings saved.');
    }

    public function follow(Request $request, string $refCode): RedirectResponse
    {
        $profile = CreatorProfile::where('ref_code', $refCode)->firstOrFail();

        CreatorFollow::firstOrCreate([
            'user_id' => $request->user()->id,
            'creator_profile_id' => $profile->id,
        ]);

        return back();
    }

    public function unfollow(Request $request, string $refCode): RedirectResponse
    {
        $profile = CreatorProfile::where('ref_code', $refCode)->firstOrFail();

        CreatorFollow::where('user_id', $request->user()->id)
            ->where('creator_profile_id', $profile->id)
            ->delete();

        return back();
    }

    /**
     * Start a creator-scoped subscription and hand the browser to the
     * payment provider. Activation stays webhook-driven.
     */
    public function subscribe(Request $request, string $refCode): SymfonyResponse
    {
        $profile = CreatorProfile::where('ref_code', $refCode)->firstOrFail();

        $validated = $request->validate([
            'region' => ['required', 'string'],
            'tier' => ['required', 'string', 'in:viewer_monthly,viewer_yearly,viewer_vip_monthly,viewer_vip_yearly'],
            'provider' => ['nullable', 'string', 'in:paystack,paypal,stripe'],
        ]);

        try {
            $payment = $this->payments->createCheckout($request->user(), null, [
                'region' => $validated['region'],
                'tier' => $validated['tier'],
                'provider' => $validated['provider'] ?? null,
                'creator_profile_id' => $profile->id,
            ]);

            $result = $this->payments->initializePayment($payment);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['subscription' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::error('Creator subscription init failed', ['profile_id' => $profile->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['subscription' => 'Could not start checkout. Try again.']);
        }

        return Inertia::location($result['authorization_url']);
    }
}
