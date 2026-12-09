<?php

declare(strict_types=1);

namespace Pterodactyl\Models\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Model;
use Pterodactyl\Models\Server;

/**
 * The owner's crash and downtime alert settings of one server. The Discord webhook URL holds
 * its secret token, so it is encrypted at rest and never leaves the panel.
 *
 * @property int $server_id
 * @property string|null $discord_webhook
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Server $server
 */
#[Fillable(['server_id', 'discord_webhook'])]
#[Hidden(['discord_webhook'])]
#[Table(name: 'server_alert_settings', key: 'server_id', incrementing: false)]
class ServerAlertSettings extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'server_id' => 'int',
            'discord_webhook' => 'encrypted',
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
}
