<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Platform\PlatformPassService;
use App\Services\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformPassController extends Controller
{
    public function __construct(
        protected PlatformPassService $pass,
        protected PricingService $pricing,
    ) {}

    /**
     * Pass status, current slots and the creators a viewer can slot in.
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $pass = $user->platformPass();

        return response()->json([
            'has_pass' => $pass !== null,
            'tier' => $pass?->tier->value,
            'is_vip' => $pass?->tier->isVipViewer() ?? false,
            'current_period_end' => $pass?->current_period_end?->toIso8601String(),
            'slot_limit' => $this->pass->creatorSlots(),
            'slots' => $this->pass->activeSelections($user)->map(fn ($selection) => [
                'creator_profile_id' => $selection->creator_profile_id,
                'name' => $selection->creatorProfile?->user?->name,
                'ref_code' => $selection->creatorProfile?->ref_code,
            ])->values(),
            'available_creators' => $this->pass->availableCreators()->map(fn ($creator) => [
                'id' => $creator->id,
                'name' => $creator->user?->name,
                'ref_code' => $creator->ref_code,
                'is_vip' => $creator->isVip(),
            ])->values(),
            'pricing' => $this->pricing->allRegionPricing(),
            'pool_pct' => (float) config('pricing.platform_pass.creator_pool_pct', 40),
        ]);
    }

    /**
     * Set the creators in the viewer's pass for this period. The count is
     * capped by config; swapping is allowed at any time within the cap.
     */
    public function slots(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'creator_profile_ids' => ['present', 'array', 'max:'.config('pricing.platform_pass.creator_slots', 5)],
            'creator_profile_ids.*' => ['integer', 'exists:creator_profiles,id'],
        ]);

        $creators = $this->pass->syncSlots($request->user(), $validated['creator_profile_ids']);

        return response()->json([
            'slots' => $creators->map(fn ($creator) => [
                'creator_profile_id' => $creator->id,
                'name' => $creator->user?->name,
                'ref_code' => $creator->ref_code,
            ])->values(),
            'slot_limit' => $this->pass->creatorSlots(),
        ]);
    }
}
