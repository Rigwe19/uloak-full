<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One creator's share of the platform pass pool for a period.
 * Paid manually through the admin creator payout flow in v1.
 */
class PlatformPoolPayout extends Model
{
    protected $fillable = [
        'creator_profile_id',
        'period_start',
        'period_end',
        'watch_seconds',
        'share_pct',
        'amount_minor',
        'currency',
        'status',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'watch_seconds' => 'integer',
            'share_pct' => 'float',
            'amount_minor' => 'integer',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function creatorProfile(): BelongsTo
    {
        return $this->belongsTo(CreatorProfile::class);
    }
}
