<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Planned maintenance: a banner for the affected players, a line on the status page and,
        // optionally, in-game warnings before it starts. `warned_minutes` is the last warning sent
        // (30, 10 or 1 minutes before the start), so each one goes out once.
        Schema::create('maintenance_windows', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->text('message');
            $table->enum('scope', ['panel', 'nodes'])->default('panel');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->boolean('in_game_warnings')->default(false);
            $table->unsignedSmallInteger('warned_minutes')->nullable();
            $table->timestamps();

            $table->index('ends_at');
            $table->index(['in_game_warnings', 'starts_at']);
        });

        // The nodes a window of scope `nodes` takes down.
        Schema::create('maintenance_window_node', function (Blueprint $table): void {
            $table->unsignedInteger('maintenance_window_id');
            $table->unsignedInteger('node_id');

            $table->primary(['maintenance_window_id', 'node_id']);
            $table->index('node_id');
            $table->foreign('maintenance_window_id')->references('id')->on('maintenance_windows')->cascadeOnDelete();
            $table->foreign('node_id')->references('id')->on('nodes')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_window_node');
        Schema::dropIfExists('maintenance_windows');
    }
};
