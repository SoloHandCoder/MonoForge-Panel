<?php

declare(strict_types=1);

namespace Pterodactyl\Models\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Model;
use Pterodactyl\Models\User;

/**
 * One daily reward an account claimed. The database allows one per account and calendar day
 * (in the panel's timezone); the tokens are credited by a `daily_reward` ledger row whose
 * reference is this claim.
 *
 * @property int $id
 * @property int|null $user_id null once the account was deleted
 * @property CarbonImmutable $claim_date
 * @property int $streak the days in a row the account claimed, this one included
 * @property int $tokens the daily amount credited
 * @property int $bonus_tokens the streak bonus credited with it (0 on most days)
 * @property CarbonImmutable $created_at
 * @property User|null $user
 */
#[Fillable(['user_id', 'claim_date', 'streak', 'tokens', 'bonus_tokens'])]
#[RouteKey('id')]
#[Table(name: 'daily_reward_claims')]
class DailyRewardClaim extends Model
{
    /** The ledger reference type of the credit. */
    public const string LEDGER_REFERENCE = 'daily_reward';

    public const null UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'claim_date' => 'immutable_date',
            'streak' => 'integer',
            'tokens' => 'integer',
            'bonus_tokens' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** The tokens this claim credited in all. */
    public function total(): int
    {
        return $this->tokens + $this->bonus_tokens;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
