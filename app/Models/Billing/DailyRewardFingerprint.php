<?php

declare(strict_types=1);

namespace Pterodactyl\Models\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Pterodactyl\Models\Model;

/**
 * A keyed hash a daily reward claim used: the network it was claimed from, the network the
 * account signed up from, or a linked Discord or Google account (TrialFingerprint). Unique per
 * day, so each of them claims once a day whichever account it is on. The hashes are personal
 * data and only matter on the day of the claim, so rows older than yesterday are pruned.
 *
 * @property int $id
 * @property int $claim_id
 * @property CarbonImmutable $claim_date
 * @property string $hash
 */
#[Fillable(['claim_id', 'claim_date', 'hash'])]
#[Hidden(['hash'])]
#[RouteKey('id')]
#[Table(name: 'daily_reward_fingerprints')]
#[WithoutTimestamps]
class DailyRewardFingerprint extends Model
{
    use MassPrunable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'claim_id' => 'integer',
            'claim_date' => 'immutable_date',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('claim_date', '<', CarbonImmutable::now()->subDay()->toDateString());
    }
}
