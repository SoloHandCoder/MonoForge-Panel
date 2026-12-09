<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Crash and downtime alerts: the owner's Discord webhook for a server (encrypted).
        Schema::create('server_alert_settings', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->text('discord_webhook')->nullable();
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });

        // One row per downtime incident: the alert goes out when it opens and "back online" once the
        // server has run steadily again, so a crash loop is one alert, not one a minute. `alerted`
        // is false when the server already had too many alerts lately.
        Schema::create('server_alert_incidents', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('server_id');
            $table->enum('kind', ['crashed', 'start_failed', 'offline']);
            $table->unsignedInteger('server_crash_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('resolved_at')->nullable();
            $table->boolean('alerted')->default(false);
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('server_crash_id')->references('id')->on('server_crashes')->nullOnDelete();
            $table->index(['server_id', 'resolved_at']);
            $table->index(['resolved_at', 'server_id']);
            $table->index('started_at');
        });

        // Whether the owner gets crash and downtime alerts by email (on by default).
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('server_alert_emails')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('server_alert_emails');
        });

        Schema::dropIfExists('server_alert_incidents');
        Schema::dropIfExists('server_alert_settings');
    }
};
