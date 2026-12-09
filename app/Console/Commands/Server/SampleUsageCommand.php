<?php

declare(strict_types=1);

namespace Pterodactyl\Console\Commands\Server;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\UsageHistory\UsageSampler;

#[Description("Records a minute of every running server's resource use for the usage history graphs.")]
#[Signature('p:server:sample-usage')]
class SampleUsageCommand extends Command
{
    public function handle(UsageSampler $sampler): int
    {
        if (! Features::on(UsageSampler::FEATURE)) {
            $this->components->info('Usage history is off; nothing was sampled.');

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Servers sampled', (string) $sampler->run());

        return self::SUCCESS;
    }
}
