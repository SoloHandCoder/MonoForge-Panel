<?php

declare(strict_types=1);

namespace Pterodactyl\Models\Share;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Pterodactyl\Models\Model;

/**
 * The votes one public server page took on one day (in the panel's timezone), counted as they
 * come in, so the weekly server of the week pick sums seven small rows per page.
 *
 * @property int $id
 * @property int $server_page_id
 * @property CarbonImmutable $day
 * @property int $votes
 */
#[Fillable(['server_page_id', 'day', 'votes'])]
#[RouteKey('id')]
#[WithoutTimestamps]
class ServerPageVoteDay extends Model
{
    use MassPrunable;

    /** The days kept: the pick reads the past week, the rest is margin. */
    public const int RETENTION_DAYS = 30;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'server_page_id' => 'int',
            'day' => 'immutable_date',
            'votes' => 'int',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('day', '<', CarbonImmutable::now()->subDays(self::RETENTION_DAYS)->toDateString());
    }
}
