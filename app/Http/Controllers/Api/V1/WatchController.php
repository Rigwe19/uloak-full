<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\StoryVisibility;
use App\Http\Controllers\Controller;
use App\Models\Story;
use App\Models\User;
use App\Services\Platform\PlatformPassService;
use App\Support\MediaUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WatchController extends Controller
{
    public function __construct(protected PlatformPassService $pass) {}

    /**
     * Viewer feed. Free stories are always returned. Paid and VIP items are
     * returned with lock metadata and no media URL unless the viewer is
     * entitled (direct creator subscription or a platform pass slot).
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = min(max((int) $request->input('per_page', 12), 1), 30);
        $cursor = $request->input('cursor');

        $stories = Story::query()
            ->with(['user:id,name', 'user.creatorProfile'])
            ->whereIn('visibility', [
                StoryVisibility::Normal->value,
                StoryVisibility::Paid->value,
                StoryVisibility::Vip->value,
            ])
            ->when($cursor !== null, fn ($query) => $query->where('id', '<', (int) $cursor))
            ->latest('id')
            ->take($perPage + 1)
            ->get();

        $hasMore = $stories->count() > $perPage;
        $stories = $stories->take($perPage);

        $followedIds = $user->creatorFollows()->pluck('creator_profile_id')->all();
        $isVip = $user->canWatchVipStories();

        $featured = $isVip
            ? Story::query()
                ->with(['user:id,name', 'user.creatorProfile'])
                ->where('visibility', StoryVisibility::Vip->value)
                ->latest()
                ->take(10)
                ->get()
                ->map(fn (Story $story) => $this->payload($story, $user, $followedIds, $request))
                ->values()
            : collect();

        return response()->json([
            'data' => $stories->map(fn (Story $story) => $this->payload($story, $user, $followedIds, $request))->values(),
            'featured' => $featured,
            'next_cursor' => $hasMore ? $stories->last()?->id : null,
            'has_more' => $hasMore,
            'is_vip_viewer' => $isVip,
            'viewer' => $this->viewerState($user),
        ]);
    }

    /**
     * VIP-only feed. Route middleware requires a VIP level.
     */
    public function featured(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $followedIds = $user->creatorFollows()->pluck('creator_profile_id')->all();

        $stories = Story::query()
            ->with(['user:id,name', 'user.creatorProfile'])
            ->where('visibility', StoryVisibility::Vip->value)
            ->latest()
            ->take(30)
            ->get();

        return response()->json([
            'data' => $stories->map(fn (Story $story) => $this->payload($story, $user, $followedIds, $request))->values(),
            'viewer' => $this->viewerState($user),
        ]);
    }

    /**
     * @param  array<int, int>  $followedIds
     * @return array<string, mixed>
     */
    protected function payload(Story $story, User $user, array $followedIds, Request $request): array
    {
        $creator = $story->user;
        $profile = $creator?->creatorProfile;
        $canWatch = $user->canWatchStory($story);

        return [
            'id' => $story->id,
            'uuid' => $story->uuid,
            'title' => $story->title,
            'description' => $story->description,
            'type' => $story->type,
            'visibility' => $story->visibility->value,
            'duration' => $story->duration,
            'thumbnail' => MediaUrl::resolve($story->thumbnail, $request),
            'file_url' => $canWatch ? MediaUrl::resolve($story->file_url, $request) : null,
            'assets' => $canWatch ? $story->assets : null,
            'created_at' => $story->created_at?->toIso8601String(),
            'likes_count' => $story->likes()->count(),
            'comments_count' => $story->comments()->count(),
            'is_liked' => $story->likes()->where('user_id', $user->id)->exists(),
            'can_watch' => $canWatch,
            'locked' => ! $canWatch,
            'creator' => $profile !== null ? [
                'id' => $profile->id,
                'name' => $creator?->name,
                'ref_code' => $profile->ref_code,
                'is_vip' => $profile->isVip(),
                'is_following' => in_array($profile->id, $followedIds, true),
                'is_subscribed' => $user->activeCreatorSubscription($profile->id) !== null,
                'in_platform_pass' => (bool) $profile->in_platform_pass,
            ] : ($creator !== null ? [
                'id' => null,
                'name' => $creator->name,
                'ref_code' => null,
                'is_vip' => false,
                'is_following' => false,
                'is_subscribed' => false,
                'in_platform_pass' => false,
            ] : null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewerState(User $user): array
    {
        $pass = $user->platformPass();

        return [
            'has_platform_pass' => $pass !== null,
            'platform_pass_tier' => $pass?->tier->value,
            'is_vip_viewer' => $user->canWatchVipStories(),
            'has_subscription' => $user->canWatchNormalStories(),
            'slot_creator_ids' => $user->passSlotCreatorIds(),
            'slot_limit' => $this->pass->creatorSlots(),
        ];
    }
}
