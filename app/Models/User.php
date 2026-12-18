<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\StoryVisibility;
use App\Enums\SubscriptionTier;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;

#[Fillable(['name', 'email', 'avatar', 'password', 'is_admin', 'role', 'house_thumbnail', 'house_pattern', 'house_pattern_upload', 'privacy_settings'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    use HasApiTokens;
    use HasFactory;
    use HasPushSubscriptions;
    use Notifiable;
    use PasskeyAuthenticatable;
    use TwoFactorAuthenticatable;

    protected $appends = ['avatar_url', 'house_thumbnail_url', 'house_pattern_upload_url'];

    private bool $platformPassResolved = false;

    private ?Subscription $platformPassCache = null;

    private bool $passSlotsResolved = false;

    /** @var array<int, int> */
    private array $passSlotsCache = [];

    public function getAvatarUrlAttribute(): string
    {
        if ($this->avatar) {
            return str_starts_with($this->avatar, 'http')
                ? $this->avatar
                : Storage::url($this->avatar);
        }

        return 'https://ui-avatars.com/api/?name='.urlencode($this->name).'&color=C0A060&background=1A1A1A';
    }

    public function getHouseThumbnailUrlAttribute(): ?string
    {
        if ($this->house_thumbnail) {
            $path = $this->house_thumbnail;
            $storageUrl = Storage::url('');

            if (str_starts_with($path, $storageUrl)) {
                $path = substr($path, strlen($storageUrl));
            }

            return str_starts_with($path, 'http')
                ? $path
                : Storage::url($path);
        }

        return null;
    }

    public function getHousePatternUploadUrlAttribute(): ?string
    {
        if ($this->house_pattern_upload) {
            $path = $this->house_pattern_upload;
            $storageUrl = Storage::url('');

            if (str_starts_with($path, $storageUrl)) {
                $path = substr($path, strlen($storageUrl));
            }

            return str_starts_with($path, 'http')
                ? $path
                : Storage::url($path);
        }

        return null;
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function devicePushTokens(): HasMany
    {
        return $this->hasMany(DevicePushToken::class);
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class, 'user_id');
    }

    public function rooms(): BelongsToMany
    {
        return $this->belongsToMany(Room::class);
    }

    public function houseMembers(): HasMany
    {
        return $this->hasMany(HouseMember::class, 'owner_id');
    }

    public function createdRooms(): HasMany
    {
        return $this->hasMany(Room::class, 'created_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'created_by');
    }

    public function stories(): HasMany
    {
        return $this->hasMany(Story::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_admin' => 'boolean',
            'role' => UserRole::class,
            'privacy_settings' => 'array',
        ];
    }

    /**
     * Default privacy toggles, merged with any persisted values.
     *
     * @return array{global_discovery: bool, member_uploads: bool, high_fidelity: bool}
     */
    public static function privacyDefaults(): array
    {
        return [
            'global_discovery' => false,
            'member_uploads' => true,
            'high_fidelity' => true,
        ];
    }

    public function privacySettings(): array
    {
        return array_merge(self::privacyDefaults(), $this->privacy_settings ?? []);
    }

    /**
     * Get the display name for passkey UI.
     */
    public function getPasskeyDisplayName(): string
    {
        return $this->name ?? $this->email;
    }

    /**
     * Get the user handle (binary-safe identifier).
     */
    public function getPasskeyUserHandle(): string
    {
        // Use the primary key as the handle; ensure it's string
        return (string) $this->getKey();
    }

    /**
     * Determine if the user has any registered passkeys.
     */
    public function hasPasskeysEnabled(): bool
    {
        return $this->passkeys()->exists();
    }

    public function isBusinessAdmin(): bool
    {
        return $this->role === UserRole::BusinessAdmin;
    }

    public function isViewer(): bool
    {
        return $this->role === UserRole::Viewer;
    }

    public function isCreatorAccount(): bool
    {
        return $this->role === UserRole::Creator;
    }

    /**
     * Landing route for this account after login or registration.
     */
    public function homePath(): string
    {
        if ($this->is_admin) {
            return '/admin';
        }

        return $this->role?->homePath() ?? '/dashboard';
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class, 'business_user_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function creatorProfile(): HasOne
    {
        return $this->hasOne(CreatorProfile::class);
    }

    public function hasCreatorProfile(): bool
    {
        return $this->creatorProfile()->exists();
    }

    public function isVipCreator(): bool
    {
        $profile = $this->creatorProfile;

        return $profile !== null && $profile->isVip();
    }

    public function creatorFollows(): HasMany
    {
        return $this->hasMany(CreatorFollow::class);
    }

    public function platformPassSelections(): HasMany
    {
        return $this->hasMany(PlatformPassSelection::class);
    }

    /**
     * Any active viewer subscription: a platform pass or a creator one.
     */
    public function activeViewerSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->where('status', 'active')
            ->where('current_period_end', '>', now())
            ->whereIn('tier', SubscriptionTier::viewerValues())
            ->latest('current_period_end')
            ->first();
    }

    /**
     * The active platform-wide pass (creator_profile_id NULL).
     */
    public function platformPass(): ?Subscription
    {
        if ($this->platformPassResolved) {
            return $this->platformPassCache;
        }

        $this->platformPassResolved = true;

        return $this->platformPassCache = $this->subscriptions()
            ->whereNull('creator_profile_id')
            ->where('status', 'active')
            ->where('current_period_end', '>', now())
            ->whereIn('tier', SubscriptionTier::viewerValues())
            ->latest('current_period_end')
            ->first();
    }

    public function activeCreatorSubscription(int $creatorProfileId): ?Subscription
    {
        return $this->subscriptions()
            ->where('creator_profile_id', $creatorProfileId)
            ->where('status', 'active')
            ->where('current_period_end', '>', now())
            ->whereIn('tier', SubscriptionTier::viewerValues())
            ->latest('current_period_end')
            ->first();
    }

    public function hasPlatformPass(): bool
    {
        return $this->platformPass() !== null;
    }

    /**
     * Active subscription to one creator, optionally requiring the VIP level.
     */
    public function hasCreatorSubscriptionFor(int $creatorProfileId, bool $vipRequired = false): bool
    {
        $tiers = $vipRequired
            ? [SubscriptionTier::ViewerVipMonthly->value, SubscriptionTier::ViewerVipYearly->value]
            : SubscriptionTier::viewerValues();

        return $this->subscriptions()
            ->where('creator_profile_id', $creatorProfileId)
            ->where('status', 'active')
            ->where('current_period_end', '>', now())
            ->whereIn('tier', $tiers)
            ->exists();
    }

    /**
     * Creator ids currently occupying this viewer's platform pass slots.
     *
     * @return array<int, int>
     */
    public function passSlotCreatorIds(): array
    {
        if ($this->passSlotsResolved) {
            return $this->passSlotsCache;
        }

        $this->passSlotsResolved = true;

        return $this->passSlotsCache = $this->platformPassSelections()
            ->where('period_end', '>', now())
            ->pluck('creator_profile_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function hasPassSlotFor(int $creatorProfileId): bool
    {
        return in_array($creatorProfileId, $this->passSlotCreatorIds(), true);
    }

    public function canWatchVipStories(): bool
    {
        $pass = $this->platformPass();

        if ($pass !== null && $pass->tier->isVipViewer()) {
            return true;
        }

        return $this->subscriptions()
            ->whereNotNull('creator_profile_id')
            ->where('status', 'active')
            ->where('current_period_end', '>', now())
            ->whereIn('tier', [SubscriptionTier::ViewerVipMonthly->value, SubscriptionTier::ViewerVipYearly->value])
            ->exists();
    }

    public function canWatchNormalStories(): bool
    {
        return $this->activeViewerSubscription() !== null;
    }

    /**
     * Entitlement for one story.
     *
     * Free stories are open to every viewer. Paid stories need a direct
     * subscription to that creator OR a platform pass slot. VIP stories
     * additionally need the VIP level from whichever subscription applies.
     */
    public function canWatchStory(Story $story): bool
    {
        if ($story->user_id !== null && $story->user_id === $this->id) {
            return true;
        }

        if (! $this->isViewer()) {
            return false;
        }

        if ($story->visibility === StoryVisibility::Normal) {
            return true;
        }

        $creatorProfileId = $story->user_id !== null
            ? CreatorProfile::where('user_id', $story->user_id)->value('id')
            : null;

        $vipRequired = $story->visibility === StoryVisibility::Vip;

        if ($creatorProfileId !== null && $this->hasCreatorSubscriptionFor((int) $creatorProfileId, $vipRequired)) {
            return true;
        }

        $pass = $this->platformPass();

        if ($pass === null) {
            return false;
        }

        if ($vipRequired && ! $pass->tier->isVipViewer()) {
            return false;
        }

        // Platform-owned content is included in the pass.
        if ($creatorProfileId === null) {
            return true;
        }

        return $this->hasPassSlotFor($creatorProfileId);
    }

    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->where('status', 'active')
            ->where('current_period_end', '>', now())
            ->latest('current_period_end')
            ->first();
    }

    public function person(): HasOne
    {
        return $this->hasOne(Person::class);
    }

    public function notifications(): MorphMany
    {
        return $this->morphMany(DatabaseNotification::class, 'notifiable');
    }

    public function markAllAsRead()
    {
        $this->notifications()->update(['read_at' => now()]);
    }
}
