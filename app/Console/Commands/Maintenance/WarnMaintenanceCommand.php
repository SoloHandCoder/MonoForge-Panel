<?php

declare(strict_types=1);

namespace Pterodactyl\Console\Commands\Maintenance;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Pterodactyl\Services\Maintenance\MaintenanceNotices;
use Pterodactyl\Services\Maintenance\MaintenanceWarnings;

#[Description('Queues the in-game warnings 30, 10 and 1 minutes before planned maintenance.')]
#[Signature('p:maintenance:warn')]
class WarnMaintenanceCommand extends Command
{
    public function handle(MaintenanceWarnings $warnings): int
    {
        if (! MaintenanceNotices::enabled()) {
            $this->components->info('Maintenance notices are off; no warnings were sent.');

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Warnings queued', (string) $warnings->run());

        return self::SUCCESS;
    }
}
