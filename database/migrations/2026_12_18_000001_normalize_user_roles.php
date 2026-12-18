<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Roles become explicit: creator | viewer | business_admin.
     *
     * Existing `user` accounts are creators (they own rooms/houses). The one
     * exception: an account that only ever consumed content (an active viewer
     * subscription, no rooms, no creator profile) becomes a viewer.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('creator')->change();
        });

        DB::table('users')->where('role', 'user')->update(['role' => 'creator']);

        $viewerTiers = [
            'viewer_monthly',
            'viewer_yearly',
            'viewer_vip_monthly',
            'viewer_vip_yearly',
        ];

        $viewerOnlyIds = DB::table('users')
            ->where('role', 'creator')
            ->whereIn('id', DB::table('subscriptions')->select('user_id')->where('status', 'active')->whereIn('tier', $viewerTiers))
            ->whereNotIn('id', DB::table('rooms')->select('created_by')->whereNotNull('created_by'))
            ->whereNotIn('id', DB::table('creator_profiles')->select('user_id'))
            ->pluck('id');

        DB::table('users')->whereIn('id', $viewerOnlyIds)->update(['role' => 'viewer']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('user')->change();
        });
    }
};
