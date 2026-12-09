<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Exceptions\Billing\DailyRewardException;
use Pterodactyl\Models\Billing\DailyRewardClaim;
use Pterodactyl\Models\Billing\DailyRewardFingerprint;
use Pterodactyl\Models\Billing\TokenTransaction;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Features\Features;

/**
 * Daily rewards: free tokens once per calendar day (in the panel's timezone), with a streak
 * bonus every DailyRewardSettings::streakDays() days in a row.
 *
 * Anti-abuse, like free trials and free-tokens coupons: one claim per account and day (a unique
 * key), a linked Discord or Google account when the admin requires one (the default), and one
 * claim per day per network (/24 or /48) and per linked account, whichever account it is on:
 * the network the reward is claimed from and the network the account signed up from are both
 * taken for the day. Those keyed hashes have a unique key per day, so two accounts claiming at
 * the same moment cannot both get through. Every claim locks the user's row first, then writes
 * the claim, its hashes and the ledger row in one transaction.
 */
class DailyRewardService
{
    public const string FEATURE = 'daily-rewards';

    public const string LINK_ACCOUNT = 'Link a Discord or Google account on your account page to claim daily rewards.';

    public const string CUSTOMERS_ONLY = 'Daily rewards are for players who have a server or have bought something.';

    public function __construct(private readonly TokenWallet $wallet, private readonly CouponService $coupons) {}

    /** The calendar day it is now in the panel's timezone. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now()->startOfDay();
    }

    /**
     * What the wallet page and the dashboard show: the amounts, the streak, whether today's
     * reward was claimed and, when it cannot be, why.
     *
     * @return array{tokens: int, streak_days: int, streak_bonus_tokens: int, streak: int, claimed_today: bool, can_claim: bool, reason: string|null, next: array{streak_day: int, tokens: int, bonus: bool}, resets_at: string}
     */
    public function status(User $user, ?string $ip): array
    {
        $today = $this->today();
        $last = $this->lastClaim($user, $today);
        $claimedToday = $last instanceof DailyRewardClaim && $last->claim_date->isSameDay($today);
        $reason = $claimedToday ? null : $this->problem($user, $ip, $today);
        $next = $this->amounts($this->streakOf($last) + 1);

        return [
            'tokens' => DailyRewardSettings::tokens(),
            'streak_days' => DailyRewardSettings::streakDays(),
            'streak_bonus_tokens' => DailyRewardSettings::streakBonus(),
            'streak' => $this->streakOf($last),
            'claimed_today' => $claimedToday,
            'can_claim' => ! $claimedToday && $reason === null,
            'reason' => $reason,
            'next' => [
                'streak_day' => $this->streakDay($next['streak']),
                'tokens' => $next['tokens'] + $next['bonus'],
                'bonus' => $next['bonus'] > 0,
            ],
            'resets_at' => $today->addDay()->toAtomString(),
        ];
    }

    /**
     * Why the user cannot claim today's reward from this address (other than having claimed
     * it), or null when they can.
     */
    public function problem(User $user, ?string $ip, ?CarbonImmutable $today = null): ?string
    {
        if (! Features::on(self::FEATURE)) {
            return 'Daily rewards are turned off.';
        }

        $identities = TrialFingerprint::linkedIdentities($user);
        if (DailyRewardSettings::requireLinkedAccount() && $identities === []) {
            return self::LINK_ACCOUNT;
        }

        if (DailyRewardSettings::requireCustomer() && ! $this->isCustomer($user)) {
            return self::CUSTOMERS_ONLY;
        }

        $taken = DailyRewardFingerprint::query()
            ->where('claim_date', ($today ?? $this->today())->toDateString())
            ->whereIn('hash', $this->fingerprints($user, $ip, $identities))
            ->exists();

        return $taken ? DailyRewardException::SHARED_TODAY : null;
    }

    /**
     * Claims today's reward: credits the daily tokens, plus the streak bonus on the last day of
     * a streak, as one `daily_reward` ledger row.
     *
     * @throws DailyRewardException
     */
    public function claim(User $user, ?string $ip): DailyRewardClaim
    {
        $today = $this->today();
        $last = $this->lastClaim($user, $today);
        throw_if($last instanceof DailyRewardClaim && $last->claim_date->isSameDay($today), DailyRewardException::alreadyClaimed());

        $problem = $this->problem($user, $ip, $today);
        if ($problem === DailyRewardException::SHARED_TODAY) {
            throw DailyRewardException::sharedToday();
        }

        if ($problem !== null) {
            throw DailyRewardException::notEligible($problem);
        }

        $identities = TrialFingerprint::linkedIdentities($user);

        // A deadlock between two claims inserting the same hash is retried; the retry then sees
        // the other claim's hash and refuses.
        return DB::transaction(function () use ($user, $ip, $today, $identities): DailyRewardClaim {
            User::query()->whereKey($user->id)->lockForUpdate()->value('id');

            $last = $this->lastClaim($user, $today);
            throw_if($last instanceof DailyRewardClaim && $last->claim_date->isSameDay($today), DailyRewardException::alreadyClaimed());

            $amounts = $this->amounts($this->streakOf($last) + 1);

            try {
                $claim = DailyRewardClaim::query()->create([
                    'user_id' => $user->id,
                    'claim_date' => $today->toDateString(),
                    'streak' => $amounts['streak'],
                    'tokens' => $amounts['tokens'],
                    'bonus_tokens' => $amounts['bonus'],
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DailyRewardException::alreadyClaimed();
            }

            foreach ($this->fingerprints($user, $ip, $identities) as $hash) {
                try {
                    DailyRewardFingerprint::query()->create(['claim_id' => $claim->id, 'claim_date' => $today->toDateString(), 'hash' => $hash]);
                } catch (UniqueConstraintViolationException) {
                    // Rolls the claim back with the transaction.
                    throw DailyRewardException::sharedToday();
                }
            }

            $description = $amounts['bonus'] > 0
                ? sprintf('Daily reward with the %d-day streak bonus', DailyRewardSettings::streakDays())
                : 'Daily reward';
            $this->wallet->credit(
                $user,
                $claim->total(),
                TokenTransaction::TYPE_DAILY_REWARD,
                $description,
                DailyRewardClaim::LEDGER_REFERENCE,
                (string) $claim->id,
                ['claim_id' => $claim->id, 'streak' => $claim->streak, 'bonus_tokens' => $claim->bonus_tokens],
            );

            return $claim;
        }, 3);
    }

    /**
     * Claims and tokens over the last days, for Shop > Daily rewards.
     *
     * @return array{today: array{claims: int, tokens: int}, last_7_days: array{claims: int, tokens: int}, last_30_days: array{claims: int, tokens: int}}
     */
    public function stats(): array
    {
        $today = $this->today();

        return [
            'today' => $this->totalsSince($today),
            'last_7_days' => $this->totalsSince($today->subDays(6)),
            'last_30_days' => $this->totalsSince($today->subDays(29)),
        ];
    }

    /**
     * The streak's position in its cycle: 1 to streakDays(), the bonus on the last.
     */
    public function streakDay(int $streak): int
    {
        return $streak < 1 ? 1 : (($streak - 1) % DailyRewardSettings::streakDays()) + 1;
    }

    /**
     * The user's claim of today or yesterday, the latest first: the one a streak continues from.
     */
    private function lastClaim(User $user, CarbonImmutable $today): ?DailyRewardClaim
    {
        return DailyRewardClaim::query()
            ->where('user_id', $user->id)
            ->where('claim_date', '>=', $today->subDay()->toDateString())
            ->latest('claim_date')
            ->first();
    }

    /** The streak a claim of today or yesterday reached; 0 without one (the streak broke). */
    private function streakOf(?DailyRewardClaim $last): int
    {
        return $last instanceof DailyRewardClaim ? $last->streak : 0;
    }

    /**
     * @return array{streak: int, tokens: int, bonus: int}
     */
    private function amounts(int $streak): array
    {
        return [
            'streak' => $streak,
            'tokens' => DailyRewardSettings::tokens(),
            'bonus' => $streak % DailyRewardSettings::streakDays() === 0 ? DailyRewardSettings::streakBonus() : 0,
        ];
    }

    /**
     * The keyed hashes a claim takes for the day: the network claimed from, the network the
     * account signed up from and its linked Discord and Google accounts.
     *
     * @param  array<'discord_hash'|'google_hash', string>  $identities
     * @return list<string>
     */
    private function fingerprints(User $user, ?string $ip, array $identities): array
    {
        $signup = User::query()->whereKey($user->id)->value('signup_subnet_hash');

        return array_values(array_unique(array_filter(
            [TrialFingerprint::subnet($ip), is_string($signup) ? $signup : null, ...array_values($identities)],
            fn (?string $hash): bool => $hash !== null && $hash !== '',
        )));
    }

    /** Whether the account owns a server or ever bought something (CouponService::hasPurchased()). */
    private function isCustomer(User $user): bool
    {
        return Server::query()->where('owner_id', $user->id)->exists() || $this->coupons->hasPurchased($user);
    }

    /**
     * @return array{claims: int, tokens: int}
     */
    private function totalsSince(CarbonImmutable $from): array
    {
        $row = DailyRewardClaim::query()
            ->where('claim_date', '>=', $from->toDateString())
            ->toBase()
            ->selectRaw('COUNT(*) AS claims, COALESCE(SUM(tokens + bonus_tokens), 0) AS tokens')
            ->first();

        $claims = $row->claims ?? null;
        $tokens = $row->tokens ?? null;

        return [
            'claims' => is_numeric($claims) ? (int) $claims : 0,
            'tokens' => is_numeric($tokens) ? (int) $tokens : 0,
        ];
    }
}
