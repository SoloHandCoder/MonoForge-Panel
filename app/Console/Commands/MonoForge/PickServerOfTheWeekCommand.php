<?php

declare(strict_types=1);

namespace Pterodactyl\Console\Commands\MonoForge;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Pterodactyl\Models\Share\ServerOfTheWeekPick;
use Pterodactyl\Services\ServerPages\ServerOfTheWeek;

#[Description("Picks this week's server of the week from the most votes of the past 7 days, unless the week already has one. Runs hourly so a missed Monday is caught up; a decided week is one cheap query.")]
#[Signature('p:monoforge:server-of-the-week')]
class PickServerOfTheWeekCommand extends Command
{
    public function handle(ServerOfTheWeek $serverOfTheWeek): int
    {
        $pick = $serverOfTheWeek->pickAutomatically();

        if ($pick instanceof ServerOfTheWeekPick) {
            $this->components->info("Picked {$pick->name} (/s/{$pick->slug}) as the server of the week with {$pick->votes} votes.");
        } else {
            $this->components->info('Nothing to pick: the week already has a server of the week, or nobody voted last week.');
        }

        return self::SUCCESS;
    }
}
