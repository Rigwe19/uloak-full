<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aggregated watch time per creator per period, used to split the
 * platform pass creator pool.
 */
class CreatorWatchStat extends Model
{
    protected $fillable = [
        'creator_profile_id',
        'period_start',
        'period_end',
        'watch_seconds',
        'unique_viewers',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'watch_seconds' => 'integer',
            'unique_viewers' => 'integer',
        ];
    }

    public function creatorProfile(): BelongsTo
    {
        return $this->belongsTo(CreatorProfile::class);
    }
}
