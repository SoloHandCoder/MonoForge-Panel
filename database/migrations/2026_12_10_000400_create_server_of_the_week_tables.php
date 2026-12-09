<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The votes each public server page took per day (in the panel's timezone), for the weekly
        // server of the week pick. Kept 30 days (ServerPageVoteDay); the vote rows themselves only
        // live for the 24 hours they block the next vote.
        Schema::create('server_page_vote_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_page_id')->constrained('server_pages')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('votes')->default(0);

            $table->unique(['server_page_id', 'day']);
            $table->index('day');
        });

        // The server of the week picks, kept as the history. The name and slug are copied so a
        // pick still reads well after its page or server is gone.
        Schema::create('server_of_the_week_picks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_page_id')->nullable()->constrained('server_pages')->nullOnDelete();
            $table->unsignedInteger('server_id')->nullable();
            $table->string('name', 191);
            $table->string('slug', 32);
            // The Monday the pick is for; the pick shows until the next Monday.
            $table->date('week_start');
            // auto (most votes in the past week) or admin.
            $table->string('source', 16);
            // The votes the page took in the 7 days before the week, for an automatic pick.
            $table->unsignedInteger('votes')->nullable();
            $table->unsignedInteger('picked_by')->nullable();
            // When an administrator cleared or replaced the pick before its week was over.
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->nullOnDelete();
            $table->foreign('picked_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['week_start', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_of_the_week_picks');
        Schema::dropIfExists('server_page_vote_days');
    }
};
