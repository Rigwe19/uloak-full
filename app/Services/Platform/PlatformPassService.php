<?php

namespace App\Services\Platform;

use App\Models\CreatorProfile;
use App\Models\PlatformPassSelection;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlatformPassService
{
    public function creatorSlots(): int
    {
        return (int) config('pricing.platform_pass.creator_slots', 5);
    }

    /**
     * Current slot period: the pass billing period when there is a pass,
     * otherwise the current calendar month.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    public function currentPeriod(User $user): array
    {
        $pass = $user->platformPass();

        if ($pass !== null) {
            return [$pass->current_period_start, $pass->current_period_end];
        }

        return [now()->startOfMonth(), now()->addMonth()->startOfMonth()];
    }

    /**
     * Replace the viewer's active slots for the current period.
     *
     * @param  array<int, int|string>  $creatorProfileIds
     * @return Collection<int, CreatorProfile>
     */
    public function syncSlots(User $user, array $creatorProfileIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $creatorProfileIds)));
        $limit = $this->creatorSlots();

        if (count($ids) > $limit) {
            throw ValidationException::withMessages([
                'creator_profile_ids' => ["Your pass includes at most {$limit} creators per period."],
            ]);
        }

        $creators = CreatorProfile::whereIn('id', $ids)->where('in_platform_pass', true)->get();

        if ($creators->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'creator_profile_ids' => ['One or more creators are not part of the platform pass.'],
            ]);
        }

        [$periodStart, $periodEnd] = $this->currentPeriod($user);

        DB::transaction(function () use ($user, $ids, $periodStart, $periodEnd) {
            $user->platformPassSelections()->where('period_end', '>', now())->delete();

            foreach ($ids as $id) {
                $user->platformPassSelections()->create([
                    'creator_profile_id' => $id,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                ]);
            }
        });

        $user->refresh();

        return $creators;
    }

    /**
     * @return Collection<int, PlatformPassSelection>
     */
    public function activeSelections(User $user): Collection
    {
        return $user->platformPassSelections()
            ->with('creatorProfile.user')
            ->where('period_end', '>', now())
            ->get();
    }

    /**
     * Creators a viewer could add to their pass.
     *
     * @return Collection<int, CreatorProfile>
     */
    public function availableCreators(): Collection
    {
        return CreatorProfile::query()
            ->with('user:id,name')
            ->where('in_platform_pass', true)
            ->orderBy('id')
            ->get();
    }
}
