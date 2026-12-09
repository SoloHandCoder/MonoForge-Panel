<?php

declare(strict_types=1);

namespace Pterodactyl\Services\UsageHistory;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerUsageSample;

/**
 * A server's usage history for the graphs on its console page: the stored rows of a range,
 * merged into evenly sized buckets (5 minutes over a day, an hour over a week, 4 hours over 30
 * days). Buckets without rows (the server was stopped) are left out, so the graphs show a gap.
 * Each answer is cached for a minute, the time until the next row arrives.
 *
 * @phpstan-type UsagePoint array{at: string, cpu: float, memory_bytes: int, disk_bytes: int, network_rx_bytes_per_second: int, network_tx_bytes_per_second: int, players: int|null}
 * @phpstan-type UsageHistoryData array{range: string, bucket_seconds: int, from: string, to: string, points: list<UsagePoint>}
 */
class UsageHistory
{
    /** Each range: the seconds it spans and the seconds one point covers. */
    public const array RANGES = [
        '24h' => ['span' => 86_400, 'bucket' => 300],
        '7d' => ['span' => 604_800, 'bucket' => 3_600],
        '30d' => ['span' => 2_592_000, 'bucket' => 14_400],
    ];

    public const string DEFAULT_RANGE = '24h';

    private const int CACHE_SECONDS = 60;

    public static function cacheKey(Server $server, string $range): string
    {
        return "usage-history:{$server->id}:{$range}";
    }

    /**
     * @return UsageHistoryData
     */
    public function read(Server $server, string $range): array
    {
        $range = array_key_exists($range, self::RANGES) ? $range : self::DEFAULT_RANGE;

        /** @var UsageHistoryData */
        return Cache::remember(self::cacheKey($server, $range), self::CACHE_SECONDS, fn (): array => $this->build($server, $range));
    }

    /**
     * @return UsageHistoryData
     */
    private function build(Server $server, string $range): array
    {
        ['span' => $span, 'bucket' => $bucket] = self::RANGES[$range];
        $to = CarbonImmutable::now();
        $from = UsageAggregate::align($to->subSeconds($span), $bucket);

        $rows = ServerUsageSample::query()
            ->where('server_id', $server->id)
            ->where('taken_at', '>=', $from)
            ->oldest('taken_at')
            ->get(['taken_at', 'samples', 'cpu', 'memory_bytes', 'disk_bytes', 'rx_bytes', 'tx_bytes', 'players']);

        /** @var array<int, non-empty-list<UsageAggregate>> $buckets */
        $buckets = [];
        foreach ($rows as $row) {
            $buckets[UsageAggregate::align($row->taken_at, $bucket)->getTimestamp()][] = UsageAggregate::fromSample($row);
        }

        $points = [];
        foreach ($buckets as $start => $parts) {
            $usage = UsageAggregate::merge($parts);
            $seconds = $usage->samples * ServerUsageSample::MINUTE;

            $points[] = [
                'at' => CarbonImmutable::createFromTimestamp($start, $to->getTimezone())->toAtomString(),
                'cpu' => round($usage->cpu / 100, 1),
                'memory_bytes' => $usage->memoryBytes,
                'disk_bytes' => $usage->diskBytes,
                'network_rx_bytes_per_second' => intdiv($usage->rxBytes, $seconds),
                'network_tx_bytes_per_second' => intdiv($usage->txBytes, $seconds),
                'players' => $usage->players,
            ];
        }

        return [
            'range' => $range,
            'bucket_seconds' => $bucket,
            'from' => $from->toAtomString(),
            'to' => $to->toAtomString(),
            'points' => $points,
        ];
    }
}
