<?php

declare(strict_types=1);

namespace Pterodactyl\Services\UsageHistory;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\ServerUsageSample;

/**
 * Once a day, merges old usage rows so a server keeps about 3,700 rows for 30 days: minute rows
 * older than a day into 5-minute rows, and 5-minute rows older than a week into hourly rows.
 * Each server is merged in its own short transaction; the sampler only ever writes the current
 * minute, so it never waits on one. Rows older than 30 days are pruned by `model:prune`.
 */
class UsageCompactor
{
    /**
     * Merges what is due; returns how many rows were merged away.
     */
    public function run(): int
    {
        $now = CarbonImmutable::now();

        return $this->compact(ServerUsageSample::MINUTE, ServerUsageSample::FIVE_MINUTES, $now->subHours(ServerUsageSample::MINUTE_ROWS_HOURS))
            + $this->compact(ServerUsageSample::FIVE_MINUTES, ServerUsageSample::HOUR, $now->subDays(ServerUsageSample::FIVE_MINUTE_ROWS_DAYS));
    }

    /**
     * Merges every `$from` row that starts before `$before` into `$to` rows.
     */
    private function compact(int $from, int $to, CarbonImmutable $before): int
    {
        // Only whole buckets are merged, so a bucket is never split between two runs.
        $cutoff = UsageAggregate::align($before, $to);

        $servers = ServerUsageSample::query()
            ->select('server_id')
            ->where('resolution', $from)
            ->where('taken_at', '<', $cutoff)
            ->distinct()
            ->get()
            ->map(fn (ServerUsageSample $row): int => $row->server_id)
            ->all();

        $merged = 0;
        foreach ($servers as $server) {
            $merged += DB::transaction(fn (): int => $this->compactServer($server, $from, $to, $cutoff));
        }

        return $merged;
    }

    private function compactServer(int $server, int $from, int $to, CarbonImmutable $cutoff): int
    {
        $rows = ServerUsageSample::query()
            ->where('server_id', $server)
            ->where('resolution', $from)
            ->where('taken_at', '<', $cutoff)
            ->oldest('taken_at')
            ->lockForUpdate()
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        /** @var array<int, non-empty-list<ServerUsageSample>> $buckets by bucket start timestamp */
        $buckets = [];
        foreach ($rows as $row) {
            $buckets[UsageAggregate::align($row->taken_at, $to)->getTimestamp()][] = $row;
        }

        // A bucket an earlier run already merged takes the new rows in (rows that arrived late).
        $existing = ServerUsageSample::query()
            ->where('server_id', $server)
            ->where('resolution', $to)
            ->whereIn('taken_at', array_map(fn (int $start): string => $this->at($start, $cutoff)->toDateTimeString(), array_keys($buckets)))
            ->lockForUpdate()
            ->get();
        foreach ($existing as $row) {
            $start = UsageAggregate::align($row->taken_at, $to)->getTimestamp();
            $buckets[$start] = [$row, ...$buckets[$start]];
        }

        $inserts = [];
        foreach ($buckets as $start => $parts) {
            $aggregate = UsageAggregate::merge(array_map(UsageAggregate::fromSample(...), $parts));
            $inserts[] = $aggregate->toRow($server, $to, $this->at($start, $cutoff));
        }

        ServerUsageSample::query()
            ->where('server_id', $server)
            ->where('resolution', $from)
            ->where('taken_at', '<', $cutoff)
            ->delete();
        if ($existing->isNotEmpty()) {
            ServerUsageSample::query()->whereIn('id', $existing->modelKeys())->delete();
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            ServerUsageSample::query()->insert($chunk);
        }

        return $rows->count();
    }

    private function at(int $timestamp, CarbonImmutable $zone): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($timestamp, $zone->getTimezone());
    }
}
