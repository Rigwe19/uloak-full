<?php

namespace App\Http\Controllers;

use App\Enums\StoryVisibility;
use App\Models\Story;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WatchController extends Controller
{
    /**
     * Viewer watch feed. Public by design:
     * - Viewer accounts see free stories plus paid/VIP items with their lock
     *   state (a direct creator subscription or a pass slot unlocks them).
     * - Guests and creator accounts see a locked discovery view.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        if ($user !== null && $user->isViewer()) {
            $isVip = $user->canWatchVipStories();

            $stories = Story::with(['user:id,name', 'user.creatorProfile'])
                ->whereIn('visibility', [
                    StoryVisibility::Normal->value,
                    StoryVisibility::Paid->value,
                    StoryVisibility::Vip->value,
                ])
                ->latest()
                ->take(30)
                ->get()
                ->map(fn (Story $story) => $this->present($story, $user));

            $featured = $isVip
                ? Story::with(['user:id,name', 'user.creatorProfile'])
                    ->where('visibility', StoryVisibility::Vip->value)
                    ->latest()
                    ->take(10)
                    ->get()
                    ->map(fn (Story $story) => $this->present($story, $user))
                : collect();

            return Inertia::render('watch/index', [
                'title' => 'Watch | Ulo of Stories',
                'locked' => false,
                'isGuest' => false,
                'isVipViewer' => $isVip,
                'hasPlatformPass' => $user->hasPlatformPass(),
                'slotCount' => count($user->passSlotCreatorIds()),
                'featured' => $featured,
                'stories' => $stories,
                'teasers' => [],
                'stats' => $this->stats(),
            ]);
        }

        return Inertia::render('watch/index', [
            'title' => 'Watch | Ulo of Stories',
            'locked' => true,
            'isGuest' => $user === null,
            'isVipViewer' => false,
            'hasPlatformPass' => false,
            'slotCount' => 0,
            'featured' => [],
            'stories' => [],
            'teasers' => $this->teasers(),
            'stats' => $this->stats(),
        ]);
    }

    /**
     * Featured VIP feed. Public by design: VIP viewers see the full feed,
     * everyone else sees a locked VIP discovery view with a VIP upsell.
     */
    public function featured(Request $request): Response
    {
        $user = $request->user();

        if ($user !== null && $user->isViewer() && $user->canWatchVipStories()) {
            $stories = Story::with(['user:id,name', 'user.creatorProfile'])
                ->where('visibility', StoryVisibility::Vip->value)
                ->latest()
                ->take(30)
                ->get()
                ->map(fn (Story $story) => $this->present($story, $user));

            return Inertia::render('watch/featured', [
                'title' => 'Featured VIP Stories | Ulo of Stories',
                'locked' => false,
                'isGuest' => false,
                'stories' => $stories,
                'teasers' => [],
                'stats' => $this->stats(),
            ]);
        }

        return Inertia::render('watch/featured', [
            'title' => 'Featured VIP Stories | Ulo of Stories',
            'locked' => true,
            'isGuest' => $user === null,
            'stories' => [],
            'teasers' => $this->teasers(onlyVip: true),
            'stats' => $this->stats(),
        ]);
    }

    /**
     * Locked discovery teasers: titles + creators only, never media.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function teasers(bool $onlyVip = false): array
    {
        $query = Story::with(['user:id,name', 'user.creatorProfile'])->latest()->take(12);

        if ($onlyVip) {
            $query->where('visibility', StoryVisibility::Vip->value);
        }

        return $query->get()
            ->map(fn (Story $story) => $this->present($story, null))
            ->all();
    }

    /**
     * @return array{normal:int,paid:int,vip:int}
     */
    protected function stats(): array
    {
        return [
            'normal' => Story::where('visibility', StoryVisibility::Normal->value)->count(),
            'paid' => Story::where('visibility', StoryVisibility::Paid->value)->count(),
            'vip' => Story::where('visibility', StoryVisibility::Vip->value)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Story $story, ?User $viewer): array
    {
        $profile = $story->user?->creatorProfile;

        return [
            'id' => $story->id,
            'uuid' => $story->uuid,
            'title' => $story->title,
            'visibility' => $story->visibility->value,
            'is_featured' => $story->visibility === StoryVisibility::Vip,
            'creator' => $story->user?->name,
            'creator_ref' => $profile?->ref_code,
            'locked' => $viewer === null || ! $viewer->canWatchStory($story),
            'created_at' => $story->created_at?->toDateString(),
        ];
    }
}
