<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Creator-scoped subscriptions: a subscription row now either belongs to
     * the platform (creator_profile_id NULL) or to one creator.
     */
    public function up(): void
    {
        Schema::table('creator_profiles', function (Blueprint $table) {
            $table->json('subscription_prices')->nullable()->after('payout_details');
            $table->boolean('subscriptions_enabled')->default(true)->after('subscription_prices');
            $table->boolean('in_platform_pass')->default(false)->after('subscriptions_enabled');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreignId('creator_profile_id')
                ->nullable()
                ->after('user_id')
                ->constrained()
                ->nullOnDelete();
        });

        // Attribution (creator_profile_id) is not scope: a platform pass bought
        // through a creator's ref link still belongs to the platform.
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('creator_subscription_profile_id')
                ->nullable()
                ->after('creator_profile_id')
                ->constrained('creator_profiles')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('creator_subscription_profile_id');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('creator_profile_id');
        });

        Schema::table('creator_profiles', function (Blueprint $table) {
            $table->dropColumn(['subscription_prices', 'subscriptions_enabled', 'in_platform_pass']);
        });
    }
};
