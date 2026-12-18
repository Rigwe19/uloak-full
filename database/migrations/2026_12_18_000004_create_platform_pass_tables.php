<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Platform pass slots + the capped creator pool.
     *
     * The pass covers a limited number of creators per viewer (slots), and a
     * fixed share of pass revenue is paid out to watched creators. Both caps
     * are what protect the platform margin.
     */
    public function up(): void
    {
        Schema::create('platform_pass_selections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('creator_profile_id')->constrained()->cascadeOnDelete();
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->timestamps();

            $table->unique(['user_id', 'creator_profile_id', 'period_start'], 'pass_selection_unique');
            $table->index(['user_id', 'period_end']);
        });

        Schema::create('creator_watch_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('creator_profile_id')->constrained()->cascadeOnDelete();
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->unsignedBigInteger('watch_seconds')->default(0);
            $table->unsignedInteger('unique_viewers')->default(0);
            $table->timestamps();

            $table->unique(['creator_profile_id', 'period_start'], 'watch_stats_unique');
        });

        Schema::create('platform_pool_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('creator_profile_id')->constrained()->cascadeOnDelete();
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->unsignedBigInteger('watch_seconds')->default(0);
            $table->decimal('share_pct', 8, 4)->default(0);
            $table->unsignedBigInteger('amount_minor')->default(0);
            $table->string('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['creator_profile_id', 'period_start'], 'pool_payout_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_pool_payouts');
        Schema::dropIfExists('creator_watch_stats');
        Schema::dropIfExists('platform_pass_selections');
    }
};
