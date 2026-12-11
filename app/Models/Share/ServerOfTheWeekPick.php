<?php

declare(strict_types=1);

namespace Pterodactyl\Models\Share;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One server of the week: picked automatically on Monday from the most votes of the past week, or
 * by an administrator. The rows are the history; the name and slug are copied at the time of the
 * pick so the history still reads after a page or server is gone.
 *
 * @property int $id
 * @property int|null $server_page_id
 * @property int|null $server_id
 * @property string $name
 * @property string $slug
 * @property CarbonImmutable $week_start the Monday the pick is for
 * @property string $source auto or admin
 * @property int|null $votes the votes of the past week, for an automatic pick
 * @property int|null $picked_by the administrator who picked it
 * @property CarbonImmutable|null $ended_at when an administrator cleared or replaced it
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ServerPage|null $page
 * @property-read Server|null $server
 * @property-read User|null $picker
 */
#[Fillable(['server_page_id', 'server_id', 'name', 'slug', 'week_start', 'source', 'votes', 'picked_by', 'ended_at'])]
#[RouteKey('id')]
class ServerOfTheWeekPick extends Model
{
    public const string SOURCE_AUTO = 'auto';

    public const string SOURCE_ADMIN = 'admin';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'server_page_id' => 'int',
            'server_id' => 'int',
            'week_start' => 'immutable_date',
            'votes' => 'int',
            'picked_by' => 'int',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ServerPage, $this>
     */
    public function page(): BelongsTo
    {
        return $this->belongsTo(ServerPage::class, 'server_page_id');
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function picker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'picked_by');
    }
}
