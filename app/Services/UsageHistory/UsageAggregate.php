<?php

declare(strict_types=1);

namespace Pterodactyl\Services\UsageHistory;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\ServerUsageSample;

/**
 * The resource use of one or more merged usage samples. Averages are weighed by the minute
 * readings behind each part, traffic is summed, disk is the newest part's and players the most.
 */
final readonly class UsageAggregate
{
    public function __construct(
        public int $samples,
        public int $cpu,
        public int $memoryBytes,
        public int $diskBytes,
        public int $rxBytes,
        public int $txBytes,
        public ?int $players,
    ) {}

    public static function fromSample(ServerUsageSample $sample): self
    {
        return new self(
            max(1, $sample->samples),
            $sample->cpu,
            $sample->memory_bytes,
            $sample->disk_bytes,
            $sample->rx_bytes,
            $sample->tx_bytes,
            $sample->players,
        );
    }

    /**
     * @param  non-empty-list<self>  $parts  oldest first
     */
    public static function merge(array $parts): self
    {
        $samples = 0;
        $cpu = 0;
        $memory = 0;
        $rx = 0;
        $tx = 0;
        $players = null;
        foreach ($parts as $part) {
            $samples += $part->samples;
            $cpu += $part->cpu * $part->samples;
            $memory += $part->memoryBytes * $part->samples;
            $rx += $part->rxBytes;
            $tx += $part->txBytes;
            if ($part->players !== null) {
                $players = max($players ?? 0, $part->players);
            }
        }

        return new self(
            $samples,
            intdiv($cpu + intdiv($samples, 2), $samples),
            intdiv($memory + intdiv($samples, 2), $samples),
            $parts[array_key_last($parts)]->diskBytes,
            $rx,
            $tx,
            $players,
        );
    }

    /** The start of the `$seconds`-long stretch the time falls in. */
    public static function align(CarbonImmutable $time, int $seconds): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp(intdiv($time->getTimestamp(), $seconds) * $seconds, $time->getTimezone());
    }

    /**
     * The row this aggregate is stored as.
     *
     * @return array{server_id: int, resolution: int, taken_at: string, samples: int, cpu: int, memory_bytes: int, disk_bytes: int, rx_bytes: int, tx_bytes: int, players: int|null}
     */
    public function toRow(int $serverId, int $resolution, CarbonImmutable $takenAt): array
    {
        return [
            'server_id' => $serverId,
            'resolution' => $resolution,
            'taken_at' => $takenAt->toDateTimeString(),
            // The column is a small integer; a row never merges more than an hour of minutes.
            'samples' => min($this->samples, 65_535),
            'cpu' => $this->cpu,
            'memory_bytes' => $this->memoryBytes,
            'disk_bytes' => $this->diskBytes,
            'rx_bytes' => $this->rxBytes,
            'tx_bytes' => $this->txBytes,
            'players' => $this->players,
        ];
    }
}
