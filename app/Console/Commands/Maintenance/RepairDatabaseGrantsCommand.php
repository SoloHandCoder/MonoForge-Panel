<?php

declare(strict_types=1);

namespace Pterodactyl\Console\Commands\Maintenance;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Pterodactyl\Extensions\DynamicDatabaseConnection;
use Pterodactyl\Models\Database;
use Pterodactyl\Services\Databases\DatabaseHostGateway;
use Throwable;

/**
 * Databases made before grants were escaped gave their user every database whose name matches
 * with "_" read as any character. This narrows those grants to the exact name; passwords and
 * data stay as they are, and running it again changes nothing.
 */
#[Description('Narrows the grants of existing server databases to exactly their own database. Safe to run again.')]
#[Signature('p:database:repair-grants {--dry-run : Only list the databases whose grant would change}')]
class RepairDatabaseGrantsCommand extends Command
{
    public function handle(DynamicDatabaseConnection $dynamic, DatabaseHostGateway $gateway): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $repaired = 0;
        $failed = 0;

        foreach (Database::query()->orderBy('database_host_id')->orderBy('id')->get() as $database) {
            try {
                $dynamic->set(DatabaseHostGateway::DEFAULT_CONNECTION_NAME, $database->database_host_id);

                if (! $gateway->hasWildcardGrant($database->database, $database->username, $database->remote)) {
                    continue;
                }

                if (! $dryRun) {
                    $gateway->narrowGrant($database->database, $database->username, $database->remote);
                }

                $repaired++;
                $this->line(($dryRun ? 'Would narrow ' : 'Narrowed ').$database->database);
            } catch (Throwable $throwable) {
                $failed++;
                report($throwable);
                $this->components->error("{$database->database}: {$throwable->getMessage()}");
            }
        }

        $this->components->info(sprintf('%s %d grant(s), %d failed.', $dryRun ? 'Would narrow' : 'Narrowed', $repaired, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
