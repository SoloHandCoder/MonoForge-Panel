<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Worlds;

use Carbon\CarbonImmutable;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * The server's `.monoforge-worlds` folder, where world archives wait to be downloaded and
 * uploads wait to be swapped in. Each item is removed when its transfer ends (or by a delayed
 * clean-up job); anything older than KEEP_HOURS is swept away at the start of the next transfer,
 * so a lost job never leaves files behind for long.
 */
final readonly class WorldWorkspace
{
    /** How long an item may stay before the next transfer sweeps it away. */
    public const int KEEP_HOURS = 3;

    public function __construct(private WorldLocator $locator) {}

    /** The folder an upload goes into. */
    public static function uploadFolder(string $upload): string
    {
        return WorldLocator::WORK_FOLDER.'/upload-'.$upload;
    }

    /** @throws DaemonConnectionException */
    public function ensure(Server $server): void
    {
        if (! isset($this->locator->entries($server, '')[WorldLocator::WORK_FOLDER])) {
            Daemon::server($server)->files()->createDirectory(WorldLocator::WORK_FOLDER, '/');
        }
    }

    /**
     * Removes items older than KEEP_HOURS, except the ones named.
     *
     * @param  list<string>  $keep  item names in the folder
     */
    public function sweep(Server $server, array $keep = []): void
    {
        try {
            $old = [];
            foreach ($this->locator->entries($server, WorldLocator::WORK_FOLDER) as $name => $entry) {
                $modified = $entry['modified'];
                if (in_array((string) $name, $keep, true) || ! is_string($modified)) {
                    continue;
                }

                if (CarbonImmutable::parse($modified)->lt(CarbonImmutable::now()->subHours(self::KEEP_HOURS))) {
                    $old[] = (string) $name;
                }
            }

            if ($old !== []) {
                Daemon::server($server)->files()->deleteFiles('/'.WorldLocator::WORK_FOLDER, $old);
            }
        } catch (Throwable $throwable) {
            // Sweeping is housekeeping: the transfer goes on, and the next one sweeps again.
            report($throwable);
        }
    }

    /** Deletes an item of the folder; one that is already gone is fine. */
    public function remove(Server $server, string $path): void
    {
        $path = mb_trim($path, '/');
        if (! str_starts_with($path, WorldLocator::WORK_FOLDER.'/')) {
            return;
        }

        try {
            Daemon::server($server)->files()->deleteFiles('/', [$path]);
        } catch (DaemonConnectionException $daemonConnectionException) {
            report_if($daemonConnectionException->getStatusCode() !== 404, $daemonConnectionException);
        }
    }
}
