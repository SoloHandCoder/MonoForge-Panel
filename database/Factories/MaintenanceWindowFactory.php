<?php

declare(strict_types=1);

namespace Database\Factories;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Pterodactyl\Models\MaintenanceWindow;

/**
 * @extends Factory<MaintenanceWindow>
 */
class MaintenanceWindowFactory extends Factory
{
    /**
     * A panel-wide window starting in two hours and lasting one.
     */
    public function definition(): array
    {
        $starts = CarbonImmutable::now()->addHours(2);

        return [
            'title' => fake()->sentence(4),
            'message' => fake()->sentence(12),
            'scope' => MaintenanceWindow::SCOPE_PANEL,
            'starts_at' => $starts,
            'ends_at' => $starts->addHour(),
            'in_game_warnings' => false,
        ];
    }
}
