<?php

declare(strict_types=1);

namespace Pterodactyl\Console\Commands\Server;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Pterodactyl\Services\UsageHistory\UsageCompactor;

#[Description('Merges old usage history rows into 5-minute and hourly rows.')]
#[Signature('p:server:compact-usage')]
class CompactUsageCommand extends Command
{
    public function handle(UsageCompactor $compactor): int
    {
        $this->components->twoColumnDetail('Rows merged', (string) $compactor->run());

        return self::SUCCESS;
    }
}
