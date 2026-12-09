<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Usage history: one row per running server a minute, merged into 5-minute rows after a
        // day and hourly rows after a week, and dropped after 30 days (ServerUsageSample).
        Schema::create('server_usage_samples', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            // The seconds the row covers from `taken_at`: 60, 300 or 3600.
            $table->unsignedSmallInteger('resolution');
            $table->timestamp('taken_at');
            // How many minute readings the row merges, to weigh averages when rows merge.
            $table->unsignedSmallInteger('samples');
            // Average CPU load in hundredths of a percent of one core.
            $table->unsignedInteger('cpu');
            $table->unsignedBigInteger('memory_bytes');
            $table->unsignedBigInteger('disk_bytes');
            // Bytes received and sent during the minutes the row merges.
            $table->unsignedBigInteger('rx_bytes');
            $table->unsignedBigInteger('tx_bytes');
            // The most players online; null when the game cannot be asked.
            $table->unsignedSmallInteger('players')->nullable();

            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->unique(['server_id', 'taken_at', 'resolution']);
            $table->index('taken_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_usage_samples');
    }
};
