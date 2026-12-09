<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Worlds;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\FileSizeTooLargeException;
use Pterodactyl\Exceptions\Worlds\WorldTransferException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Games\GameDetector;
use Pterodactyl\Services\Games\GameResolver;

/**
 * Finds a server's worlds through the Wings file API.
 *
 * Minecraft: a world is a folder in the server root with a level.dat; Bukkit-style servers keep
 * the nether and the end beside it as "<world>_nether" and "<world>_the_end", which go with it.
 * The world the server loads is `level-name` in server.properties ("world" when unset).
 *
 * Terraria: a world is a .wld file (with tModLoader's .twld beside it) in the worlds folder the
 * common eggs use; the world the server loads is the egg's WORLD_NAME startup variable.
 *
 * @phpstan-type WorldEntry array{name: string, current: bool, files: list<string>, modified: string|null, size: int|null}
 * @phpstan-type WorldListing array{game: string, directory: string, current: string|null, worlds: list<WorldEntry>}
 */
final class WorldLocator
{
    public const array COMPANION_SUFFIXES = ['_nether', '_the_end'];

    /** Terraria's world files besides the .wld: tModLoader's data and the backups Terraria keeps. */
    public const array TERRARIA_COMPANIONS = ['.twld', '.wld.bak', '.twld.bak'];

    /** Where the folder of temporary world archives and uploads lives, in the server root. */
    public const string WORK_FOLDER = '.monoforge-worlds';

    /** A world name the panel creates: letters, digits, spaces, dots, dashes and underscores. */
    public const string NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 _.-]{0,47}$/';

    /** The startup variables the common Terraria, TShock and tModLoader eggs name the world with. */
    public const array TERRARIA_VARIABLES = ['WORLD_NAME', 'WORLDNAME', 'WORLD'];

    /** Where the common Terraria eggs keep worlds, most common first; the first is created when none exists. */
    private const array TERRARIA_FOLDERS = ['saves/Worlds', 'Worlds', 'worlds', '.local/share/Terraria/Worlds', '.local/share/Terraria/tModLoader/Worlds'];

    /** Root folders that are never a Minecraft world, so they are not opened to look. */
    private const array NOT_WORLDS = ['plugins', 'mods', 'config', 'configs', 'logs', 'libraries', 'cache', 'versions', 'crash-reports', 'bundler', 'defaultconfigs', 'kubejs', 'scripts', 'resourcepacks', 'datapacks', 'journeymap', 'backups'];

    /** Most root folders opened to look for a level.dat. */
    private const int MAX_PROBES = 24;

    private const int MAX_PROPERTIES_BYTES = 1024 * 1024;

    /**
     * The game whose worlds the panel knows, for this server.
     *
     * @throws WorldTransferException
     */
    public static function game(Server $server): string
    {
        $slug = GameResolver::slugFor($server);
        if ($slug === GameDetector::MINECRAFT || $slug === GameDetector::TERRARIA) {
            return $slug;
        }

        throw new WorldTransferException('World upload and download is only for Minecraft and Terraria servers.');
    }

    /** Whether the panel would create a world of this name. */
    public static function validName(string $name): bool
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_ends_with($name, '.') || str_ends_with($name, ' ')) {
            return false;
        }

        foreach (self::COMPANION_SUFFIXES as $suffix) {
            if (str_ends_with(mb_strtolower($name), $suffix)) {
                return false;
            }
        }

        return ! str_ends_with(mb_strtolower($name), '.wld');
    }

    /** Where a Terraria world goes when the server has no worlds folder yet. */
    public static function defaultTerrariaFolder(): string
    {
        return self::TERRARIA_FOLDERS[0];
    }

    /**
     * @return WorldListing
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    public function worlds(Server $server): array
    {
        return self::game($server) === GameDetector::MINECRAFT ? $this->minecraft($server) : $this->terraria($server);
    }

    /**
     * One world by name, or null.
     *
     * @return WorldEntry|null
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    public function find(Server $server, string $name): ?array
    {
        foreach ($this->worlds($server)['worlds'] as $world) {
            if ($world['name'] === $name) {
                return $world;
            }
        }

        return null;
    }

    /**
     * Whether anything already uses the name: a world, its companion files, or any other file.
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    public function nameTaken(Server $server, string $name): bool
    {
        if (self::game($server) === GameDetector::MINECRAFT) {
            $taken = array_map(mb_strtolower(...), array_keys($this->entries($server, '')));
            $wanted = array_map(fn (string $suffix): string => mb_strtolower($name.$suffix), ['', ...self::COMPANION_SUFFIXES]);

            return array_intersect($wanted, $taken) !== [];
        }

        $folder = $this->terrariaFolder($server);
        if ($folder === null) {
            return false;
        }

        $taken = array_map(mb_strtolower(...), array_keys($this->entries($server, $folder)));

        return in_array(mb_strtolower($name.'.wld'), $taken, true) || in_array(mb_strtolower($name.'.twld'), $taken, true);
    }

    /**
     * The world the Minecraft server loads: `level-name` in server.properties.
     *
     * @throws DaemonConnectionException
     */
    public function levelName(Server $server): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $this->properties($server)) ?: [] as $line) {
            if (preg_match('/^\s*level-name\s*[=:]\s*(.*)$/', $line, $match) === 1) {
                $value = mb_trim((string) preg_replace('/\\\\(.)/', '$1', $match[1]));

                return $value === '' ? 'world' : $value;
            }
        }

        return 'world';
    }

    /**
     * Points server.properties' `level-name` at a world, keeping every other line.
     *
     * @throws DaemonConnectionException
     * @throws WorldTransferException when server.properties is too large to rewrite safely
     */
    public function setLevelName(Server $server, string $name): void
    {
        $lines = preg_split('/\r\n|\r|\n/', $this->properties($server, strict: true)) ?: [];
        $found = false;
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*level-name\s*[=:]/', $line) === 1) {
                $lines[$index] = 'level-name='.$name;
                $found = true;
                break;
            }
        }

        if (! $found) {
            if (end($lines) === '') {
                array_pop($lines);
            }

            $lines[] = 'level-name='.$name;
            $lines[] = '';
        }

        Daemon::server($server)->files()->putContent('server.properties', implode("\n", $lines));
    }

    /**
     * The folder Terraria worlds are kept in, or null when the server has none yet.
     *
     * @throws DaemonConnectionException
     */
    public function terrariaFolder(Server $server): ?string
    {
        foreach (self::TERRARIA_FOLDERS as $folder) {
            try {
                Daemon::server($server)->files()->getDirectory('/'.$folder);

                return $folder;
            } catch (DaemonConnectionException $daemonConnectionException) {
                throw_if($daemonConnectionException->getStatusCode() !== 404, $daemonConnectionException);
            }
        }

        return null;
    }

    /** The egg's startup variable that names the Terraria world, or null. */
    public function terrariaVariable(Server $server): ?EggVariable
    {
        $variables = $server->resolvedVariables();
        foreach (self::TERRARIA_VARIABLES as $name) {
            $variable = $variables->first(fn (EggVariable $variable): bool => $variable->env_variable === $name);
            if ($variable instanceof EggVariable) {
                return $variable;
            }
        }

        return null;
    }

    /**
     * A folder's entries by name: whether each is a file, when it changed and its size.
     *
     * @return array<string, array{file: bool, symlink: bool, modified: string|null, size: int|null}>
     *
     * @throws DaemonConnectionException
     */
    public function entries(Server $server, string $folder): array
    {
        try {
            $listing = Daemon::server($server)->files()->getDirectory('/'.mb_ltrim($folder, '/'));
        } catch (DaemonConnectionException $daemonConnectionException) {
            if ($daemonConnectionException->getStatusCode() === 404) {
                return [];
            }

            throw $daemonConnectionException;
        }

        $found = [];
        foreach ($listing as $entry) {
            $name = $entry['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $found[$name] = [
                    'file' => ($entry['file'] ?? false) === true,
                    'symlink' => ($entry['symlink'] ?? false) === true,
                    'modified' => $entry['modified'] ?? null,
                    'size' => $entry['size'] ?? null,
                ];
            }
        }

        return $found;
    }

    /**
     * @return WorldListing
     *
     * @throws DaemonConnectionException
     */
    private function minecraft(Server $server): array
    {
        $current = $this->levelName($server);
        $root = $this->entries($server, '');

        $folders = [];
        foreach ($root as $name => $entry) {
            $name = (string) $name;
            if ($entry['file'] || $entry['symlink'] || str_starts_with($name, '.') || in_array(mb_strtolower($name), self::NOT_WORLDS, true)) {
                continue;
            }

            $folders[$name] = $entry;
        }

        // The current world first, so it is always looked at.
        uksort($folders, fn (string $a, string $b): int => ($b === $current) <=> ($a === $current) ?: strcmp($a, $b));

        $worlds = [];
        $probes = 0;
        foreach ($folders as $name => $entry) {
            if ($this->companionOf($name, $folders) !== null) {
                continue;
            }

            if (++$probes > self::MAX_PROBES) {
                break;
            }

            if (! isset($this->entries($server, $name)['level.dat'])) {
                continue;
            }

            $files = [$name];
            foreach (self::COMPANION_SUFFIXES as $suffix) {
                if (isset($folders[$name.$suffix])) {
                    $files[] = $name.$suffix;
                }
            }

            $worlds[] = ['name' => $name, 'current' => $name === $current, 'files' => $files, 'modified' => $entry['modified'], 'size' => null];
        }

        usort($worlds, fn (array $a, array $b): int => $b['current'] <=> $a['current'] ?: strcmp($a['name'], $b['name']));

        return ['game' => GameDetector::MINECRAFT, 'directory' => '', 'current' => $current, 'worlds' => $worlds];
    }

    /**
     * @return WorldListing
     *
     * @throws DaemonConnectionException
     */
    private function terraria(Server $server): array
    {
        $variable = $this->terrariaVariable($server);
        $current = null;
        if ($variable instanceof EggVariable) {
            $value = mb_trim((string) ($variable->server_value ?? $variable->default_value));
            $value = basename(str_replace('\\', '/', $value));
            $value = str_ends_with(mb_strtolower($value), '.wld') ? mb_substr($value, 0, -4) : $value;
            $current = $value === '' ? null : $value;
        }

        $folder = $this->terrariaFolder($server);
        $worlds = [];
        if ($folder !== null) {
            $entries = $this->entries($server, $folder);
            foreach ($entries as $name => $entry) {
                $name = (string) $name;
                if (! $entry['file'] || $entry['symlink'] || ! str_ends_with(mb_strtolower($name), '.wld')) {
                    continue;
                }

                $world = mb_substr($name, 0, -4);
                $files = [$name];
                foreach (self::TERRARIA_COMPANIONS as $suffix) {
                    if (isset($entries[$world.$suffix])) {
                        $files[] = $world.$suffix;
                    }
                }

                $worlds[] = ['name' => $world, 'current' => $world === $current, 'files' => $files, 'modified' => $entry['modified'], 'size' => $entry['size']];
            }
        }

        usort($worlds, fn (array $a, array $b): int => $b['current'] <=> $a['current'] ?: strcmp($a['name'], $b['name']));

        return ['game' => GameDetector::TERRARIA, 'directory' => $folder ?? self::defaultTerrariaFolder(), 'current' => $current, 'worlds' => $worlds];
    }

    /**
     * The world a "<world>_nether" or "<world>_the_end" folder belongs to, when that world is there.
     *
     * @param  array<string, mixed>  $folders
     */
    private function companionOf(string $name, array $folders): ?string
    {
        foreach (self::COMPANION_SUFFIXES as $suffix) {
            if (str_ends_with($name, $suffix)) {
                $base = mb_substr($name, 0, -mb_strlen($suffix));
                if ($base !== '' && isset($folders[$base])) {
                    return $base;
                }
            }
        }

        return null;
    }

    /**
     * server.properties, or '' when there is none. A file too large to read counts as empty when
     * only reading, and stops a rewrite ($strict) so it is never replaced by a shorter one.
     *
     * @throws DaemonConnectionException
     * @throws WorldTransferException
     */
    private function properties(Server $server, bool $strict = false): string
    {
        try {
            return Daemon::server($server)->files()->getContent('server.properties', self::MAX_PROPERTIES_BYTES);
        } catch (DaemonConnectionException $daemonConnectionException) {
            if ($daemonConnectionException->getStatusCode() === 404) {
                return '';
            }

            throw $daemonConnectionException;
        } catch (FileSizeTooLargeException) {
            throw_if($strict, WorldTransferException::class, 'server.properties is too large for the panel to change. Set level-name in it yourself.');

            return '';
        }
    }
}
