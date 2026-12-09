<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Worlds;

use Carbon\CarbonImmutable;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Worlds\WorldTransferException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Games\GameDetector;
use Throwable;

/**
 * Swaps an uploaded world .zip into a server, in steps the ImportWorldJob runs in order:
 *
 *  1. prepare(): the .zip in the upload folder is checked from its file list (WorldArchive:
 *     no path leaving the folder, no links, exactly one world), extracted by Wings into that
 *     folder, and the extracted world is checked again (a level.dat, or the .wld file);
 *  2. the job backs the server up when the user may and the server has a free slot, and stops
 *     the server, waiting for both without sleeping;
 *  3. swap(): the world it replaces (with its nether and end, or its .twld) is moved aside as
 *     "<name>-old-<time>" when asked to keep it, otherwise deleted, which the request only
 *     allows after a backup or the user's explicit confirmation; then the new world is moved
 *     into place, and for an added world `level-name` (or the egg's world variable) is set.
 *
 * Until step 3 nothing outside the upload folder changes. The upload folder is removed at the
 * end either way.
 *
 * @phpstan-import-type WorldPlan from WorldArchive
 */
final readonly class WorldImporter
{
    public const string REPLACE = 'replace';

    public const string ADD = 'add';

    public function __construct(
        private WorldLocator $locator,
        private WorldArchiveReader $reader,
        private UpdatesServerVariable $variables,
    ) {}

    /** The largest upload the server's node takes, in bytes (its upload limit in Admin > Nodes). */
    public static function maxBytes(Server $server): int
    {
        return max(1, (int) $server->node->upload_size) * 1024 * 1024;
    }

    /**
     * Whether a backup is made before the swap: the user may create backups and the server
     * has a free backup slot.
     */
    public static function canBackup(Server $server, User $user): bool
    {
        $limit = (int) $server->backup_limit;

        return $user->can('backup.create', $server) && $limit > 0 && $server->backups()->nonFailed()->count() < $limit;
    }

    /**
     * Checks the uploaded .zip, extracts it in its folder and finds the world in it.
     *
     * @return WorldPlan root: the world folder relative to the server root
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    public function prepare(Server $server, string $upload): array
    {
        $game = WorldLocator::game($server);
        $folder = WorldWorkspace::uploadFolder($upload);

        $zips = [];
        foreach ($this->locator->entries($server, $folder) as $name => $entry) {
            if ($entry['file'] && str_ends_with(mb_strtolower((string) $name), '.zip')) {
                $zips[(string) $name] = $entry;
            }
        }

        throw_if($zips === [], WorldTransferException::class, 'The upload was not found. Upload the .zip again.');
        throw_if(count($zips) > 1, WorldTransferException::class, 'More than one .zip was uploaded. Upload one world at a time.');

        $zip = array_key_first($zips);
        $size = $zips[$zip]['size'];
        throw_if(is_int($size) && $size > self::maxBytes($server), WorldTransferException::class, 'The upload is larger than this server allows.');

        $entries = $this->reader->entries($server, $folder.'/'.$zip, self::maxBytes($server));
        $plan = $game === GameDetector::MINECRAFT ? WorldArchive::minecraft($entries) : WorldArchive::terraria($entries);

        Daemon::server($server)->files()->decompressFile('/'.$folder, $zip);
        // The .zip itself and the folder macOS zips add are not part of the world.
        $leftovers = isset($this->locator->entries($server, $folder)['__MACOSX']) ? [$zip, '__MACOSX'] : [$zip];
        Daemon::server($server)->files()->deleteFiles('/'.$folder, $leftovers);

        $root = mb_rtrim($folder.'/'.$plan['root'], '/');
        $extracted = $this->locator->entries($server, $root);
        $expected = $plan['file'] ?? 'level.dat';
        throw_if(! isset($extracted[$expected]) || ! $extracted[$expected]['file'] || $extracted[$expected]['symlink'], WorldTransferException::class, 'The world could not be extracted from the .zip. Check that it opens on your computer and try again.');

        $plan['root'] = $root;
        // Companions are named relative to the archive: Minecraft's sit beside the world folder,
        // Terraria's beside the .wld file.
        $plan['companions'] = array_map(
            fn (string $companion): string => $game === GameDetector::MINECRAFT ? $folder.'/'.$companion : $root.'/'.$companion,
            $plan['companions'],
        );

        return $plan;
    }

    /**
     * Moves the prepared world into place.
     *
     * @param  WorldPlan  $plan  from prepare()
     * @param  string  $world  the world to replace, or the name of the world to add
     * @return string what happened to the world, for the page
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    public function swap(Server $server, array $plan, string $mode, string $world, bool $keepOld): string
    {
        $game = WorldLocator::game($server);
        $files = Daemon::server($server)->files();
        $stamp = CarbonImmutable::now()->format('Y-m-d-His');

        if ($game === GameDetector::MINECRAFT) {
            $folder = '';
            $old = $mode === self::REPLACE ? ($this->locator->find($server, $world)['files'] ?? []) : [];
            $moves = [['from' => $plan['root'], 'to' => $world]];
            foreach ($plan['companions'] as $companion) {
                foreach (WorldLocator::COMPANION_SUFFIXES as $suffix) {
                    if (str_ends_with($companion, $suffix)) {
                        $moves[] = ['from' => $companion, 'to' => $world.$suffix];
                    }
                }
            }

            $aside = fn (string $name): string => str_starts_with($name, $world) ? $world.'-old-'.$stamp.mb_substr($name, mb_strlen($world)) : $name.'-old-'.$stamp;
        } else {
            $folder = $this->locator->terrariaFolder($server);
            if ($folder === null) {
                $folder = WorldLocator::defaultTerrariaFolder();
                $this->createFolders($server, $folder);
            }

            $old = $mode === self::REPLACE ? ($this->locator->find($server, $world)['files'] ?? []) : [];
            $source = (string) $plan['file'];
            $moves = [['from' => $plan['root'].'/'.$source, 'to' => $folder.'/'.$world.'.wld']];
            foreach ($plan['companions'] as $companion) {
                $moves[] = ['from' => $companion, 'to' => $folder.'/'.$world.'.twld'];
            }

            $aside = fn (string $name): string => str_starts_with($name, $world.'.') ? $world.'-old-'.$stamp.mb_substr($name, mb_strlen($world)) : $name.'-old-'.$stamp;
        }

        throw_if($mode === self::REPLACE && $old === [], WorldTransferException::class, "There is no world called {$world} on this server any more, so nothing was changed.");
        throw_if($mode === self::ADD && $this->locator->nameTaken($server, $world), WorldTransferException::class, "Something called {$world} already exists on this server, so nothing was changed.");

        $prefix = $folder === '' ? '' : $folder.'/';
        $setAside = [];
        if ($old !== [] && $keepOld) {
            foreach ($old as $name) {
                $setAside[] = ['from' => $prefix.$name, 'to' => $prefix.$aside($name)];
            }

            $files->renameFiles('/', $setAside);
        } elseif ($old !== []) {
            $files->deleteFiles('/'.$folder, $old);
        }

        try {
            $files->renameFiles('/', $moves);
        } catch (Throwable $throwable) {
            // Put a world that was kept aside back where it was; a deleted one is in the backup.
            if ($setAside !== []) {
                try {
                    $files->renameFiles('/', array_map(fn (array $move): array => ['from' => $move['to'], 'to' => $move['from']], $setAside));
                } catch (Throwable) {
                    // The copy is still there under its "-old-" name.
                }
            }

            throw $throwable;
        }

        if ($mode === self::ADD) {
            return $this->makeCurrent($server, $game, $world);
        }

        return $keepOld
            ? "The world {$world} was replaced. The old one was kept as {$aside($world)}."
            : "The world {$world} was replaced.";
    }

    /** @throws DaemonConnectionException */
    private function makeCurrent(Server $server, string $game, string $world): string
    {
        if ($game === GameDetector::MINECRAFT) {
            $this->locator->setLevelName($server, $world);

            return "The world {$world} was added and the server now loads it.";
        }

        $variable = $this->locator->terrariaVariable($server);
        if ($variable instanceof EggVariable && $variable->user_editable) {
            $this->variables->update($server, $variable->id, $world);

            return "The world {$world} was added and the server now loads it.";
        }

        return "The world {$world} was added. Pick it in the server's world settings to play it.";
    }

    /** @throws DaemonConnectionException */
    private function createFolders(Server $server, string $path): void
    {
        $parent = '';
        foreach (explode('/', $path) as $part) {
            if (! isset($this->locator->entries($server, $parent)[$part])) {
                Daemon::server($server)->files()->createDirectory($part, '/'.$parent);
            }

            $parent = mb_ltrim($parent.'/'.$part, '/');
        }
    }
}
