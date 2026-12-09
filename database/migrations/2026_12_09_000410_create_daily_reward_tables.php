<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The ledger types before this migration. */
    private const array TYPES = ['purchase', 'refund', 'chargeback', 'server_charge', 'addon_charge', 'ai_usage', 'admin_adjust', 'correction', 'coupon', 'referral'];

    public function up(): void
    {
        // Daily rewards: one claim per account and calendar day (panel timezone), enforced by the
        // database. `streak` counts the days in a row the account claimed, this one included.
        Schema::create('daily_reward_claims', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->date('claim_date');
            $table->unsignedInteger('streak');
            $table->unsignedBigInteger('tokens');
            $table->unsignedBigInteger('bonus_tokens')->default(0);
            $table->timestamp('created_at')->useCurrent();

            // Kept when the account goes, so the totals in Shop > Daily rewards stay right.
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->unique(['user_id', 'claim_date']);
            $table->index('claim_date');
        });

        // The keyed hashes a claim used (the network it was claimed from, the network the account
        // signed up from, its linked Discord and Google accounts): each may claim once a day, so
        // a second account on the same network or login cannot claim again. Only today's and
        // yesterday's rows are needed; older ones are pruned every night.
        Schema::create('daily_reward_fingerprints', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('claim_id');
            $table->date('claim_date');
            $table->char('hash', 64);

            $table->foreign('claim_id')->references('id')->on('daily_reward_claims')->cascadeOnDelete();
            $table->unique(['claim_date', 'hash']);
        });

        Schema::table('token_transactions', function (Blueprint $table): void {
            $table->enum('type', [...self::TYPES, 'daily_reward'])->change();
        });
    }

    public function down(): void
    {
        // The narrowed enum has no `daily_reward`: keep those ledger rows (balances depend on
        // them) as admin adjustments, which is what they are without the feature.
        DB::table('token_transactions')->where('type', 'daily_reward')->update(['type' => 'admin_adjust']);

        Schema::table('token_transactions', function (Blueprint $table): void {
            $table->enum('type', self::TYPES)->change();
        });

        Schema::dropIfExists('daily_reward_fingerprints');
        Schema::dropIfExists('daily_reward_claims');
    }
};
