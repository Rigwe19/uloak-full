<?php

use App\Http\Controllers\Api\FeedController;
use App\Http\Controllers\Api\V1\AuthController as V1AuthController;
use App\Http\Controllers\Api\V1\BillingController as V1BillingController;
use App\Http\Controllers\Api\V1\CommentController as V1CommentController;
use App\Http\Controllers\Api\V1\CreatorController as V1CreatorController;
use App\Http\Controllers\Api\V1\DashboardController as V1DashboardController;
use App\Http\Controllers\Api\V1\DevicePushTokenController as V1PushTokenController;
use App\Http\Controllers\Api\V1\EventController as V1EventController;
use App\Http\Controllers\Api\V1\HouseAccessController as V1HouseAccessController;
use App\Http\Controllers\Api\V1\NotificationController as V1NotificationController;
use App\Http\Controllers\Api\V1\PlatformPassController as V1PlatformPassController;
use App\Http\Controllers\Api\V1\RoomController as V1RoomController;
use App\Http\Controllers\Api\V1\RoomMemberController as V1RoomMemberController;
use App\Http\Controllers\Api\V1\SearchController as V1SearchController;
use App\Http\Controllers\Api\V1\ShareController as V1ShareController;
use App\Http\Controllers\Api\V1\StoryController as V1StoryController;
use App\Http\Controllers\Api\V1\SubscriptionController as V1SubscriptionController;
use App\Http\Controllers\Api\V1\TributeController as V1TributeController;
use App\Http\Controllers\Api\V1\WatchController as V1WatchController;
use App\Http\Controllers\AssemblyAIWebhookController;
use App\Http\Controllers\DriveImportController;
use App\Http\Controllers\LikeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Webhooks (no auth, outside versioning)
|--------------------------------------------------------------------------
*/
Route::post('/webhooks/assemblyai', [AssemblyAIWebhookController::class, 'handle']);

/*
|--------------------------------------------------------------------------
| API v1 — Mobile (Sanctum bearer)
| Base URL: {APP_URL}/api/v1
| Auth: Authorization: Bearer <sanctum_token> (from POST /login or Fortify)
| All responses: JSON with { data, message, pagination, ... } — see API.md
|--------------------------------------------------------------------------
*/
/*
|--------------------------------------------------------------------------
| Legacy aliases (keep /api/feed working for existing tests/clients)
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/feed', FeedController::class)->name('api.feed.legacy');
    Route::post('/drive/import', [DriveImportController::class, 'download'])->name('api.drive.import.legacy');
});

Route::prefix('v1')->group(function () {
    // Public (no auth) — pricing + guest share (must be fetchable without login)
    Route::get('/pricing', [V1BillingController::class, 'pricing'])->name('api.v1.pricing');
    Route::get('/share/rooms/{slug}', [V1ShareController::class, 'showRoom'])->name('api.v1.share.rooms.show');
    Route::get('/creators/{refCode}', [V1CreatorController::class, 'show'])->name('api.v1.creators.show');
    Route::post('/share/rooms/{slug}/tributes', [V1TributeController::class, 'storeShare'])->middleware('throttle:guest-media')->name('api.v1.share.rooms.tributes.store');
    Route::post('/share/rooms/{slug}/candles', [V1TributeController::class, 'lightCandleShare'])->name('api.v1.share.rooms.candles.store');
    Route::post('/share/rooms/{slug}/comments', [V1CommentController::class, 'storeShare'])->name('api.v1.share.rooms.comments.store');

    // Auth — public (Sanctum token issuance)
    Route::post('/login', [V1AuthController::class, 'login'])->middleware('throttle:login')->name('api.v1.login');
    Route::post('/register', [V1AuthController::class, 'register'])->middleware('throttle:6,1')->name('api.v1.register');

    // Authenticated
    Route::middleware('auth:sanctum')->group(function () {
        // Auth
        Route::get('/me', [V1AuthController::class, 'me'])->name('api.v1.me');
        Route::post('/logout', [V1AuthController::class, 'logout'])->name('api.v1.logout');
        Route::post('/me/push-token', [V1PushTokenController::class, 'store'])->name('api.v1.me.push-token.store');
        Route::delete('/me/push-token', [V1PushTokenController::class, 'destroy'])->name('api.v1.me.push-token.destroy');

        // Dashboard + Analytics (mobile home)
        Route::get('/dashboard', [V1DashboardController::class, 'index'])->name('api.v1.dashboard')->middleware('role:creator,business_admin');
        Route::get('/analytics', [V1DashboardController::class, 'analytics'])->name('api.v1.analytics')->middleware('role:creator,business_admin');

        // Rooms — mirrors RoomController web but JSON via Resources + StoreRoomRequest/UpdateRoomRequest
        Route::get('/rooms', [V1RoomController::class, 'index'])->name('api.v1.rooms.index')->middleware('role:creator,business_admin');
        Route::post('/rooms', [V1RoomController::class, 'store'])->name('api.v1.rooms.store')->middleware('role:creator,business_admin');
        Route::get('/rooms/{room}', [V1RoomController::class, 'show'])->name('api.v1.rooms.show')->middleware('role:creator,business_admin');
        Route::put('/rooms/{room}', [V1RoomController::class, 'update'])->name('api.v1.rooms.update')->middleware('role:creator,business_admin');
        Route::patch('/rooms/{room}', [V1RoomController::class, 'update'])->middleware('role:creator,business_admin');
        Route::delete('/rooms/{room}', [V1RoomController::class, 'destroy'])->name('api.v1.rooms.destroy')->middleware('role:creator,business_admin');

        // Stories (per room) + single story + processing status
        Route::get('/rooms/{room}/stories', [V1StoryController::class, 'index'])->name('api.v1.rooms.stories.index')->middleware('role:creator,business_admin');
        Route::post('/rooms/{room}/stories', [V1StoryController::class, 'store'])->middleware(['contributions.open', 'throttle:guest-media'])->name('api.v1.rooms.stories.store')->middleware('role:creator,business_admin');
        Route::get('/stories/{story}', [V1StoryController::class, 'show'])->name('api.v1.stories.show');
        Route::delete('/stories/{story}', [V1StoryController::class, 'destroy'])->name('api.v1.stories.destroy')->middleware('role:creator,business_admin');
        Route::get('/stories/{story}/processing-status', [V1StoryController::class, 'processingStatus'])->name('api.v1.stories.processing-status')->middleware('role:creator,business_admin');

        // Feed / Reels — vertical video (Story type=video), cursor pagination
        Route::get('/rooms/{room}/feed', [V1RoomController::class, 'feed'])->name('api.v1.rooms.feed')->middleware('role:creator,business_admin');
        Route::get('/feed', FeedController::class)->name('api.v1.feed'); // legacy: ?room=&cursor=
        Route::post('/drive/import', [DriveImportController::class, 'download'])->name('api.v1.drive.import');

        // Search
        Route::get('/search', [V1SearchController::class, 'index'])->name('api.v1.search');

        // Notifications
        Route::get('/notifications', [V1NotificationController::class, 'index'])->name('api.v1.notifications.index');
        Route::post('/notifications/{id}/read', [V1NotificationController::class, 'markAsRead'])->name('api.v1.notifications.read');
        Route::post('/notifications/read-all', [V1NotificationController::class, 'markAllAsRead'])->name('api.v1.notifications.read-all');

        // House access (family vault) — token verify + CRUD
        Route::post('/house/verify', [V1HouseAccessController::class, 'verify'])->name('api.v1.house.verify')->middleware('role:creator,business_admin');
        Route::get('/house/members', [V1HouseAccessController::class, 'index'])->name('api.v1.house.members.index')->middleware('role:creator,business_admin');
        Route::post('/house/members', [V1HouseAccessController::class, 'store'])->name('api.v1.house.members.store')->middleware('role:creator,business_admin');
        Route::delete('/house/members/{houseMember}', [V1HouseAccessController::class, 'destroy'])->name('api.v1.house.members.destroy')->middleware('role:creator,business_admin');

        // Billing — checkout create + status polling + verify (idempotent)
        Route::post('/billing/checkout', [V1BillingController::class, 'checkout'])->name('api.v1.billing.checkout');
        Route::get('/billing/payments/{payment}/status', [V1BillingController::class, 'status'])->name('api.v1.billing.status');
        Route::post('/billing/payments/{payment}/verify', [V1BillingController::class, 'verify'])->name('api.v1.billing.verify');

        // Subscriptions — Family Archive + Viewer Standard/VIP (same tiers as web)
        Route::get('/subscriptions', [V1SubscriptionController::class, 'index'])->name('api.v1.subscriptions.index');
        Route::post('/subscriptions', [V1SubscriptionController::class, 'store'])->name('api.v1.subscriptions.store');
        Route::post('/subscriptions/{subscription}/cancel', [V1SubscriptionController::class, 'cancel'])->name('api.v1.subscriptions.cancel');

        // Creators — become a creator (creator accounts only) + own subscription pricing
        Route::post('/creators', [V1CreatorController::class, 'store'])->middleware('role:creator')->name('api.v1.creators.store');
        Route::patch('/creators/pricing', [V1CreatorController::class, 'updatePricing'])->middleware('role:creator')->name('api.v1.creators.pricing');

        // Viewer watch feeds + creator follows/subscriptions (viewer accounts only)
        Route::get('/watch', [V1WatchController::class, 'index'])->middleware('role:viewer')->name('api.v1.watch.index');
        Route::get('/watch/featured', [V1WatchController::class, 'featured'])->middleware(['role:viewer', 'viewer:vip'])->name('api.v1.watch.featured');
        Route::post('/creators/{refCode}/follow', [V1CreatorController::class, 'follow'])->middleware('role:viewer')->name('api.v1.creators.follow');
        Route::delete('/creators/{refCode}/follow', [V1CreatorController::class, 'unfollow'])->middleware('role:viewer')->name('api.v1.creators.unfollow');
        Route::post('/creators/{refCode}/subscribe', [V1CreatorController::class, 'subscribe'])->middleware('role:viewer')->name('api.v1.creators.subscribe');

        // Platform pass (all-access): status + creator slots
        Route::get('/platform-pass', [V1PlatformPassController::class, 'show'])->middleware('role:viewer')->name('api.v1.platform-pass.show');
        Route::post('/platform-pass/slots', [V1PlatformPassController::class, 'slots'])->middleware('role:viewer')->name('api.v1.platform-pass.slots');

        // Likes (re-use web LikeController logic — keep simple for mobile)
        Route::post('/stories/{story}/likes', [LikeController::class, 'toggle'])->name('api.v1.stories.likes.toggle');
        Route::get('/stories/{story}/likes/status', [LikeController::class, 'status'])->name('api.v1.stories.likes.status');

        // Tributes & Candles (v1 JSON) — mirrors web TributeController but returns JSON for mobile
        Route::post('/rooms/{room}/tributes', [V1TributeController::class, 'store'])->middleware(['role:creator,business_admin', 'contributions.open'])->name('api.v1.rooms.tributes.store');
        Route::post('/rooms/{room}/candles', [V1TributeController::class, 'lightCandle'])->middleware(['role:creator,business_admin', 'contributions.open'])->name('api.v1.rooms.candles.store');
        Route::patch('/tributes/{tribute}/approve', [V1TributeController::class, 'approve'])->middleware('role:creator,business_admin')->name('api.v1.tributes.approve');
        Route::patch('/candles/{candle}/approve', [V1TributeController::class, 'approveCandle'])->middleware('role:creator,business_admin')->name('api.v1.candles.approve');
        Route::delete('/tributes/{tribute}', [V1TributeController::class, 'destroy'])->middleware('role:creator,business_admin')->name('api.v1.tributes.destroy');

        // Events (V1 JSON mirror of web EventController)
        Route::get('/events', [V1EventController::class, 'index'])->name('api.v1.events.index')->middleware('role:creator,business_admin');
        Route::post('/events', [V1EventController::class, 'store'])->name('api.v1.events.store')->middleware('role:creator,business_admin');
        Route::get('/events/{event}', [V1EventController::class, 'show'])->name('api.v1.events.show')->middleware('role:creator,business_admin');
        Route::delete('/events/{event}', [V1EventController::class, 'destroy'])->name('api.v1.events.destroy')->middleware('role:creator,business_admin');
        Route::post('/events/{event}/stories', [V1EventController::class, 'storeStory'])->name('api.v1.events.stories.store')->middleware('role:creator,business_admin');

        // Room members (family access) — mirror web RoomController@members
        Route::get('/rooms/{room}/members', [V1RoomMemberController::class, 'index'])->name('api.v1.rooms.members.index')->middleware('role:creator,business_admin');
        Route::post('/rooms/{room}/members', [V1RoomMemberController::class, 'store'])->name('api.v1.rooms.members.store')->middleware('role:creator,business_admin');
        Route::delete('/rooms/{room}/members/{member}', [V1RoomMemberController::class, 'destroy'])->name('api.v1.rooms.members.destroy')->middleware('role:creator,business_admin');
        Route::post('/rooms/{room}/members/{member}/regenerate-token', [V1RoomMemberController::class, 'regenerateToken'])->name('api.v1.rooms.members.regenerate')->middleware('role:creator,business_admin');

        // Comments — stories + share (guest)
        Route::get('/stories/{story}/comments', [V1CommentController::class, 'index'])->name('api.v1.stories.comments.index');
        Route::post('/stories/{story}/comments', [V1CommentController::class, 'store'])->name('api.v1.stories.comments.store');
        // Share/guest comment handled via authenticated room route above; guest via public below
    });
});
