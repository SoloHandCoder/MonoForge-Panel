<?php

declare(strict_types=1);

namespace Pterodactyl\Services\UsageHistory;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Servers\ReadsServerStates;
use Pterodactyl\Data\ServerState;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerUsageSample;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Query\ServerQuery;
use Throwable;

/**
 * Once a minute, writes one usage row for every running server.
 *
 * The readings come from the shared resource cache (ReadsServerStates: one Wings pool per batch,
 * and the crash doctor that runs just before usually leaves them fresh), so sampling adds no
 * Wings calls of its own most minutes. Stopped servers get no row. Players come from ServerQuery,
 * whose answers auto-sleep and the public pages share for 30 seconds; asking stops after a short
 * budget so a slow game never holds up the run, and games that keep timing out are skipped.
 *
 * Wings reports network traffic as counters since the server started; each row holds the bytes
 * of the minute before it, from the counters remembered in the cache.
 */
class UsageSampler
{
    public const string FEATURE = 'usage-history';

    /** Servers read from Wings at once. */
    public const int BATCH = 100;

    /** How long a run may spend asking games for their players. */
    public const float PLAYER_BUDGET_SECONDS = 15.0;

    /** Traffic counters are remembered this long; an older baseline is no baseline. */
    private const int NETWORK_STATE_MINUTES = 10;

    private float $playerDeadline = 0.0;

    public function __construct(
        private readonly ReadsServerStates $states,
        private readonly ServerQuery $query,
    ) {}

    public static function networkKey(Server $server): string
    {
        return "usage-history:network:{$server->uuid}";
    }

    /**
     * Samples every running server; returns how many rows were written.
     */
    public function run(): int
    {
        if (! Features::on(self::FEATURE)) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $minute = $now->startOfMinute();
        $this->playerDeadline = microtime(true) + self::PLAYER_BUDGET_SECONDS;
        $written = 0;

        $this->servers()->chunkById(self::BATCH, function (Collection $servers) use ($now, $minute, &$written): void {
            /** @var Collection<int, Server> $servers */
            $readings = $this->states->read($servers);
            $rows = [];

            foreach ($servers as $server) {
                $reading = $readings[$server->uuid] ?? null;
                if (! $reading instanceof ServerState || $reading->state !== 'running') {
                    continue;
                }

                [$rx, $tx] = $this->traffic($server, $reading, $now);

                $rows[] = (new UsageAggregate(
                    1,
                    (int) round(max(0, $reading->cpuAbsolute) * 100),
                    max(0, $reading->memoryBytes),
                    max(0, $reading->diskBytes),
                    $rx,
                    $tx,
                    $this->players($server),
                ))->toRow($server->id, ServerUsageSample::MINUTE, $minute);
            }

            if ($rows !== []) {
                // A second run in the same minute keeps the first row.
                $written += ServerUsageSample::query()->insertOrIgnore($rows);
            }
        });

        return $written;
    }

    /**
     * Servers that can run: installed, not suspended, not being transferred, on a node that is
     * not under maintenance.
     *
     * @return Builder<Server>
     */
    private function servers(): Builder
    {
        return Server::query()
            ->whereNull('status')
            ->whereDoesntHave('transfer')
            ->whereHas('node', fn (Builder $query): Builder => $query->where('maintenance_mode', false))
            ->with(['node', 'egg']);
    }

    /**
     * The bytes received and sent in the last minute.
     *
     * @return array{int, int}
     */
    private function traffic(Server $server, ServerState $reading, CarbonImmutable $now): array
    {
        $key = self::networkKey($server);
        $previous = Cache::get($key);
        Cache::put($key, ['rx' => $reading->networkRxBytes, 'tx' => $reading->networkTxBytes, 'at' => $now->getTimestamp()], now()->addMinutes(self::NETWORK_STATE_MINUTES));

        if (! is_array($previous) || ! is_int($previous['rx'] ?? null) || ! is_int($previous['tx'] ?? null) || ! is_int($previous['at'] ?? null)) {
            return [0, 0];
        }

        $elapsed = max(1, $now->getTimestamp() - $previous['at']);
        // The counters start again at zero when the server restarts.
        $restarted = $reading->uptime < $elapsed * 1000
            || $reading->networkRxBytes < $previous['rx']
            || $reading->networkTxBytes < $previous['tx'];

        $rx = $restarted ? $reading->networkRxBytes : $reading->networkRxBytes - $previous['rx'];
        $tx = $restarted ? $reading->networkTxBytes : $reading->networkTxBytes - $previous['tx'];

        // A run that came late spreads its traffic over the minutes it covers.
        $share = min(1.0, ServerUsageSample::MINUTE / $elapsed);

        return [max(0, (int) round($rx * $share)), max(0, (int) round($tx * $share))];
    }

    private function players(Server $server): ?int
    {
        if (! ServerQuery::supports($server) || $this->query->isUnresponsive($server)) {
            return null;
        }

        // Past the budget only answers already cached are used.
        if (microtime(true) > $this->playerDeadline && ! Cache::has(ServerQuery::cacheKey($server))) {
            return null;
        }

        try {
            $online = $this->query->status($server)?->online;
        } catch (Throwable) {
            return null;
        }

        return $online === null ? null : min(max(0, $online), 65_535);
    }
}
