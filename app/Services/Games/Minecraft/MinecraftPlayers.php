<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Games\Minecraft;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use JsonException;
use Pterodactyl\Actions\Servers\ReadServerState;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Exceptions\Games\MinecraftPlayerException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\FileSizeTooLargeException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Query\QueryStatus;
use Pterodactyl\Services\Query\ServerQuery;

/**
 * The Players page of a Minecraft Java server: who is online, the whitelist, the operators and
 * the bans.
 *
 * The lists are the server's own JSON files (whitelist.json, ops.json, banned-players.json and
 * banned-ips.json), read and written as text through Wings' file API. While the server runs, a
 * change is the matching console command (`whitelist add`, `op`, `ban`, `pardon`, ...) so it
 * applies at once and the server writes the file itself; while it is stopped the panel edits the
 * file, which the server reads when it starts. A server that is starting or stopping is left
 * alone, since an edit then could be lost. Changes to one server run one at a time.
 *
 * @phpstan-type PlayerEntry array{uuid: string|null, name: string}
 * @phpstan-type OpEntry array{uuid: string|null, name: string, level: int, bypasses_player_limit: bool}
 * @phpstan-type BanEntry array{uuid: string|null, name: string, created: string|null, source: string|null, expires: string|null, reason: string|null}
 * @phpstan-type IpBanEntry array{ip: string, created: string|null, source: string|null, expires: string|null, reason: string|null}
 * @phpstan-type Overview array{
 *     state: string,
 *     running: bool,
 *     online_mode: bool,
 *     whitelist_enabled: bool,
 *     online: array{available: bool, count: int|null, max: int|null, players: list<string>},
 *     whitelist: list<PlayerEntry>,
 *     ops: list<OpEntry>,
 *     bans: list<BanEntry>,
 *     ip_bans: list<IpBanEntry>|null,
 *     problems: list<string>,
 * }
 * @phpstan-type Change array{method: 'command'|'file', name: string|null, uuid: string|null}
 */
final readonly class MinecraftPlayers
{
    /** The largest list file the panel reads (a list of thousands of players is far smaller). */
    public const int MAX_FILE_BYTES = 1024 * 1024;

    /** What the panel writes as the source of a ban it adds to the file, like the console does. */
    public const string BAN_SOURCE = 'Server';

    public const string DEFAULT_BAN_REASON = 'Banned by an operator.';

    public function __construct(
        private ReadsServerState $states,
        private SendsServerCommands $commands,
        private ServerQuery $query,
        private MojangProfiles $mojang,
    ) {}

    /**
     * @return Overview
     *
     * @throws DaemonConnectionException
     */
    public function overview(Server $server, bool $withIpBans): array
    {
        $state = $this->states->read($server)->state;
        $running = $state === 'running';
        $properties = $this->properties($server);
        $problems = [];

        $raw = [];
        foreach (MinecraftPlayerList::cases() as $list) {
            if ($list->byIp() && ! $withIpBans) {
                continue;
            }

            try {
                $raw[$list->value] = $this->read($server, $list);
            } catch (MinecraftPlayerException $exception) {
                $raw[$list->value] = [];
                $problems[] = $exception->getMessage();
            }
        }

        $status = $running ? $this->query->status($server) : null;

        return [
            'state' => $state,
            'running' => $running,
            'online_mode' => $this->onlineMode($properties),
            'whitelist_enabled' => ($properties['white-list'] ?? 'false') === 'true',
            'online' => [
                'available' => $status instanceof QueryStatus,
                'count' => $status?->online,
                'max' => $status?->max,
                'players' => $status instanceof QueryStatus ? $this->sortNames($status->players) : [],
            ],
            'whitelist' => $this->sorted(array_map($this->playerEntry(...), $this->named($raw['whitelist'] ?? []))),
            'ops' => $this->sorted(array_map($this->opEntry(...), $this->named($raw['ops'] ?? []))),
            'bans' => $this->sorted(array_map($this->banEntry(...), $this->named($raw['bans'] ?? []))),
            'ip_bans' => $withIpBans ? array_map($this->ipBanEntry(...), $this->addressed($raw['ip-bans'] ?? [])) : null,
            'problems' => $problems,
        ];
    }

    /**
     * Adds a player (by name) or an IP address to a list.
     *
     * @return Change
     *
     * @throws MinecraftPlayerException
     */
    public function add(Server $server, MinecraftPlayerList $list, string $target, ?string $reason = null): array
    {
        return $this->locked($server, function () use ($server, $list, $target, $reason): array {
            $running = $this->runningForChange($server);
            $entries = $this->read($server, $list);

            throw_if($this->find($entries, $list, $target) !== null, MinecraftPlayerException::class, $list->alreadyMessage($target));

            $reason = $reason === null || mb_trim($reason) === '' ? null : mb_trim($reason);

            if ($list->byIp()) {
                if ($running) {
                    $this->commands->send($server, $list->addCommand($target, $reason));

                    return ['method' => 'command', 'name' => null, 'uuid' => null];
                }

                $entries[] = $this->banFields(['ip' => $target], $reason);
                $this->write($server, $list, $entries);

                return ['method' => 'file', 'name' => null, 'uuid' => null];
            }

            $properties = $this->properties($server);
            $profile = $this->profile($properties, $target, $running);

            if ($running) {
                $this->commands->send($server, $list->addCommand($profile['name'], $reason));

                return ['method' => 'command', 'name' => $profile['name'], 'uuid' => $profile['uuid']];
            }

            throw_if($profile['uuid'] === null, MinecraftPlayerException::class, 'Mojang did not answer. Try again in a minute.', Response::HTTP_BAD_GATEWAY);

            $entry = ['uuid' => $profile['uuid'], 'name' => $profile['name']];
            $entries[] = match ($list) {
                MinecraftPlayerList::Ops => [...$entry, 'level' => $this->opLevel($properties), 'bypassesPlayerLimit' => false],
                MinecraftPlayerList::Bans => $this->banFields($entry, $reason),
                default => $entry,
            };
            $this->write($server, $list, $entries);

            return ['method' => 'file', 'name' => $profile['name'], 'uuid' => $profile['uuid']];
        });
    }

    /**
     * Removes a player (by name, any case) or an IP address from a list.
     *
     * @return Change
     *
     * @throws MinecraftPlayerException
     */
    public function remove(Server $server, MinecraftPlayerList $list, string $target): array
    {
        return $this->locked($server, function () use ($server, $list, $target): array {
            $running = $this->runningForChange($server);
            $entries = $this->read($server, $list);
            $index = $this->find($entries, $list, $target);

            throw_if($index === null, MinecraftPlayerException::class, $list->missingMessage($target), Response::HTTP_NOT_FOUND);

            $found = $entries[$index];
            // The name as the file spells it, unless it is not a plain Minecraft name: it goes into
            // a console command, and the file can be edited by anyone with file access.
            $listed = $found['name'] ?? null;
            $name = $list->byIp() ? null : (is_string($listed) && preg_match(MojangProfiles::NAME_PATTERN, $listed) === 1 ? $listed : $target);
            $uuid = is_string($found['uuid'] ?? null) ? $found['uuid'] : null;

            if ($running) {
                $this->commands->send($server, $list->removeCommand($name ?? $target));

                return ['method' => 'command', 'name' => $name, 'uuid' => $uuid];
            }

            unset($entries[$index]);
            $this->write($server, $list, array_values($entries));

            return ['method' => 'file', 'name' => $name, 'uuid' => $uuid];
        });
    }

    /**
     * Kicks a player from the running server.
     *
     * @throws MinecraftPlayerException
     * @throws DaemonConnectionException
     */
    public function kick(Server $server, string $name, ?string $reason = null): void
    {
        throw_unless($this->runningForChange($server), MinecraftPlayerException::class, 'Players can only be kicked while the server is running.', Response::HTTP_CONFLICT);

        $reason = $reason === null || mb_trim($reason) === '' ? null : mb_trim($reason);
        $this->commands->send($server, $reason === null ? "kick {$name}" : "kick {$name} {$reason}");
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws MinecraftPlayerException
     */
    private function locked(Server $server, callable $callback): mixed
    {
        try {
            return Cache::lock('minecraft-players:'.$server->uuid, 30)->block(10, $callback);
        } catch (LockTimeoutException) {
            throw new MinecraftPlayerException('Another change to the players of this server is still running. Try again in a moment.', Response::HTTP_CONFLICT);
        }
    }

    /**
     * Whether the server runs now (a fresh reading, not the cached one): changes then go
     * through the console. A server that is starting or stopping is refused.
     *
     * @throws MinecraftPlayerException
     * @throws DaemonConnectionException
     */
    private function runningForChange(Server $server): bool
    {
        Cache::forget(ReadServerState::cacheKey($server));
        $state = $this->states->read($server)->state;

        throw_if(
            in_array($state, ['starting', 'stopping'], true),
            MinecraftPlayerException::class,
            'The server is starting or stopping. Try again once it is running or stopped.',
            Response::HTTP_CONFLICT,
        );

        return $state === 'running';
    }

    /**
     * The account to add: from the name on an offline-mode server, otherwise from Mojang. A
     * running server looks the name up itself, so when Mojang is busy the name is still sent.
     *
     * @param  array<string, string>  $properties
     * @return array{uuid: string|null, name: string}
     *
     * @throws MinecraftPlayerException
     */
    private function profile(array $properties, string $name, bool $running): array
    {
        if (! $this->onlineMode($properties)) {
            return ['uuid' => MojangProfiles::offlineUuid($name), 'name' => $name];
        }

        try {
            $profile = $this->mojang->find($name);
        } catch (MinecraftPlayerException $minecraftPlayerException) {
            if ($running) {
                return ['uuid' => null, 'name' => $name];
            }

            throw $minecraftPlayerException;
        }

        throw_if($profile === null, MinecraftPlayerException::class, "No Minecraft account is called {$name}.");

        return $profile;
    }

    /**
     * The entries of a list file, as the server wrote them (unknown fields are kept when the
     * panel writes the file back). A missing file is an empty list.
     *
     * @return list<array<string, mixed>>
     *
     * @throws MinecraftPlayerException when the file is too large or not a JSON list
     * @throws DaemonConnectionException
     */
    private function read(Server $server, MinecraftPlayerList $list): array
    {
        $content = $this->content($server, $list->file(), self::MAX_FILE_BYTES);
        if ($content === null || mb_trim($content) === '') {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        throw_unless(is_array($decoded) && array_is_list($decoded), MinecraftPlayerException::class, "{$list->file()} is not a valid list. Fix or delete it in Files first.");

        $entries = [];
        foreach ($decoded as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     *
     * @throws DaemonConnectionException
     */
    private function write(Server $server, MinecraftPlayerList $list, array $entries): void
    {
        $json = json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        Daemon::server($server)->files()->putContent($list->file(), $json);
    }

    /**
     * A file's text, or null when it does not exist.
     *
     * @throws MinecraftPlayerException
     * @throws DaemonConnectionException
     */
    private function content(Server $server, string $file, int $limit): ?string
    {
        try {
            return Daemon::server($server)->files()->getContent($file, $limit);
        } catch (DaemonConnectionException $exception) {
            if ($exception->getStatusCode() === Response::HTTP_NOT_FOUND) {
                return null;
            }

            throw $exception;
        } catch (FileSizeTooLargeException) {
            throw new MinecraftPlayerException("{$file} is too large for the panel to read.");
        }
    }

    /**
     * server.properties as key => value; empty when it is missing or unreadable.
     *
     * @return array<string, string>
     *
     * @throws DaemonConnectionException
     */
    private function properties(Server $server): array
    {
        try {
            $content = $this->content($server, 'server.properties', 256 * 1024) ?? '';
        } catch (MinecraftPlayerException) {
            return [];
        }

        $properties = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = mb_trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $properties[mb_trim($key)] = mb_trim($value);
        }

        return $properties;
    }

    /** @param  array<string, string>  $properties */
    private function onlineMode(array $properties): bool
    {
        return mb_strtolower($properties['online-mode'] ?? 'true') !== 'false';
    }

    /**
     * The level a new operator gets: the server's op-permission-level, 4 by default, as `op` does.
     *
     * @param  array<string, string>  $properties
     */
    private function opLevel(array $properties): int
    {
        $level = $properties['op-permission-level'] ?? '4';

        return ctype_digit($level) ? max(1, min(4, (int) $level)) : 4;
    }

    /**
     * @param  array<string, string>  $entry
     * @return array<string, string>
     */
    private function banFields(array $entry, ?string $reason): array
    {
        return [
            ...$entry,
            'created' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s O'),
            'source' => self::BAN_SOURCE,
            'expires' => 'forever',
            'reason' => $reason ?? self::DEFAULT_BAN_REASON,
        ];
    }

    /**
     * The index of the entry for a name (any case) or an address.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function find(array $entries, MinecraftPlayerList $list, string $target): ?int
    {
        foreach ($entries as $index => $entry) {
            $value = $entry[$list->byIp() ? 'ip' : 'name'] ?? null;
            if (is_string($value) && mb_strtolower($value) === mb_strtolower($target)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function named(array $entries): array
    {
        return array_values(array_filter($entries, fn (array $entry): bool => $this->text($entry, 'name') !== null));
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function addressed(array $entries): array
    {
        return array_values(array_filter($entries, fn (array $entry): bool => $this->text($entry, 'ip') !== null));
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return PlayerEntry
     */
    private function playerEntry(array $entry): array
    {
        return ['uuid' => $this->text($entry, 'uuid'), 'name' => $this->text($entry, 'name') ?? ''];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return OpEntry
     */
    private function opEntry(array $entry): array
    {
        return [
            ...$this->playerEntry($entry),
            'level' => is_int($entry['level'] ?? null) ? $entry['level'] : 4,
            'bypasses_player_limit' => ($entry['bypassesPlayerLimit'] ?? false) === true,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return BanEntry
     */
    private function banEntry(array $entry): array
    {
        return [...$this->playerEntry($entry), ...$this->banDetails($entry)];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return IpBanEntry
     */
    private function ipBanEntry(array $entry): array
    {
        return ['ip' => $this->text($entry, 'ip') ?? '', ...$this->banDetails($entry)];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{created: string|null, source: string|null, expires: string|null, reason: string|null}
     */
    private function banDetails(array $entry): array
    {
        return [
            'created' => $this->text($entry, 'created'),
            'source' => $this->text($entry, 'source'),
            'expires' => $this->text($entry, 'expires'),
            'reason' => $this->text($entry, 'reason'),
        ];
    }

    /** @param  array<string, mixed>  $entry */
    private function text(array $entry, string $key): ?string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @template TEntry of array{name: string}
     *
     * @param  list<TEntry>  $entries
     * @return list<TEntry>
     */
    private function sorted(array $entries): array
    {
        usort($entries, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $entries;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function sortNames(array $names): array
    {
        $names = array_values(array_unique($names));
        usort($names, strcasecmp(...));

        return $names;
    }
}
