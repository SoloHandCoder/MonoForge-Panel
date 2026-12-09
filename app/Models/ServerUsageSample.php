<?php

declare(strict_types=1);

namespace Pterodactyl\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The resource use of a running server over a stretch of time, for the usage history graphs.
 *
 * The sampler writes one row a minute per running server (`resolution` 60). The daily compaction
 * merges minute rows older than a day into 5-minute rows and 5-minute rows older than a week
 * into hourly rows; rows older than 30 days are pruned. A stopped server has no rows, so the
 * graphs show a gap.
 *
 * @property int $id
 * @property int $server_id
 * @property int $resolution the seconds the row covers from `taken_at`
 * @property CarbonImmutable $taken_at the start of the stretch, aligned to `resolution`
 * @property int $samples how many minute readings the row merges
 * @property int $cpu average CPU load in hundredths of a percent of one core
 * @property int $memory_bytes average memory use
 * @property int $disk_bytes disk use at the end of the stretch
 * @property int $rx_bytes bytes received during the sampled minutes
 * @property int $tx_bytes bytes sent during the sampled minutes
 * @property int|null $players the most players online, or null when the game cannot be asked
 * @property-read Server $server
 */
#[Fillable(['server_id', 'resolution', 'taken_at', 'samples', 'cpu', 'memory_bytes', 'disk_bytes', 'rx_bytes', 'tx_bytes', 'players'])]
#[RouteKey('id')]
#[Table(name: 'server_usage_samples')]
#[WithoutTimestamps]
class ServerUsageSample extends Model
{
    use MassPrunable;

    public const int MINUTE = 60;

    public const int FIVE_MINUTES = 300;

    public const int HOUR = 3600;

    /** Minute rows older than this many hours are merged into 5-minute rows. */
    public const int MINUTE_ROWS_HOURS = 24;

    /** 5-minute rows older than this many days are merged into hourly rows. */
    public const int FIVE_MINUTE_ROWS_DAYS = 7;

    /** Rows are kept this long. */
    public const int RETENTION_DAYS = 30;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'server_id' => 'int',
            'resolution' => 'int',
            'taken_at' => 'immutable_datetime',
            'samples' => 'int',
            'cpu' => 'int',
            'memory_bytes' => 'int',
            'disk_bytes' => 'int',
            'rx_bytes' => 'int',
            'tx_bytes' => 'int',
            'players' => 'int',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('taken_at', '<', CarbonImmutable::now()->subDays(self::RETENTION_DAYS));
    }
}
