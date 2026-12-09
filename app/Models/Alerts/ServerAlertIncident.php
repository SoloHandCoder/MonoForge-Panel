<?php

declare(strict_types=1);

namespace Pterodactyl\Models\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerCrash;

/**
 * A stretch of downtime: the server crashed, failed to start or went offline unexpectedly. The
 * owner is alerted when it opens; it is resolved, with a "back online" follow-up, once the
 * server has run steadily again. While it is open, further crashes send nothing.
 *
 * @property int $id
 * @property int $server_id
 * @property string $kind crashed, start_failed or offline
 * @property int|null $server_crash_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $resolved_at
 * @property bool $alerted whether the owner was alerted (not when the server had too many alerts lately)
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Server $server
 * @property-read ServerCrash|null $crash
 */
#[Fillable(['server_id', 'kind', 'server_crash_id', 'started_at', 'resolved_at', 'alerted'])]
#[RouteKey('id')]
#[Table(name: 'server_alert_incidents')]
class ServerAlertIncident extends Model
{
    use MassPrunable;

    public const string KIND_CRASHED = 'crashed';

    public const string KIND_START_FAILED = 'start_failed';

    public const string KIND_OFFLINE = 'offline';

    /** Incidents are kept this long. */
    public const int RETENTION_DAYS = 30;

    protected $attributes = [
        'alerted' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'server_id' => 'int',
            'server_crash_id' => 'int',
            'alerted' => 'bool',
            'started_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<ServerCrash, $this>
     */
    public function crash(): BelongsTo
    {
        return $this->belongsTo(ServerCrash::class, 'server_crash_id');
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('started_at', '<', CarbonImmutable::now()->subDays(self::RETENTION_DAYS));
    }
}
