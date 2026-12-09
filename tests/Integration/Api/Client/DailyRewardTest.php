<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Client\DailyRewardTest;

use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Pterodactyl\Enum\OAuthProvider;
use Pterodactyl\Exceptions\Billing\DailyRewardException;
use Pterodactyl\Models\Billing\DailyRewardClaim;
use Pterodactyl\Models\Billing\DailyRewardFingerprint;
use Pterodactyl\Models\Billing\TokenTransaction;
use Pterodactyl\Models\User;
use Pterodactyl\Models\UserOAuthAccount;
use Pterodactyl\Services\Billing\DailyRewardService;
use Pterodactyl\Services\Billing\DailyRewardSettings;
use Pterodactyl\Services\Billing\TokenWallet;
use Pterodactyl\Services\Billing\TrialFingerprint;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

uses(ClientApiIntegrationTestCase::class);

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:00'));
    Features::instance()->store(['daily-rewards' => true]);
    DailyRewardSettings::store(['tokens' => 10, 'streak_days' => 7, 'streak_bonus_tokens' => 50, 'require_linked_account' => true, 'require_customer' => false]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** A user with a linked Discord account, which a daily reward needs by default. */
function claimer(?string $discordId = null): User
{
    $user = User::factory()->create();
    UserOAuthAccount::query()->create(['user_id' => $user->id, 'provider' => OAuthProvider::Discord, 'provider_user_id' => $discordId ?? (string) (800000 + $user->id)]);

    return $user;
}

function claimAs(User $user, string $ip = '198.51.100.7'): TestResponse
{
    return test()->actingAs($user)->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/client/account/daily-reward');
}

function statusOf(User $user, string $ip = '198.51.100.7'): TestResponse
{
    return test()->actingAs($user)->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/api/client/account/daily-reward');
}

/** Past claims of the user on the days before today, the oldest first, making a streak. */
function pastStreak(User $user, int $days): void
{
    for ($i = $days; $i >= 1; $i--) {
        DailyRewardClaim::query()->create([
            'user_id' => $user->id,
            'claim_date' => CarbonImmutable::now()->subDays($i)->toDateString(),
            'streak' => $days - $i + 1,
            'tokens' => 10,
            'bonus_tokens' => 0,
        ]);
    }
}

test('a claim credits the daily tokens once a day with its own ledger entry', function (): void {
    $user = claimer();

    statusOf($user)->assertOk()
        ->assertJsonPath('can_claim', true)
        ->assertJsonPath('claimed_today', false)
        ->assertJsonPath('streak', 0)
        ->assertJsonPath('next.streak_day', 1)
        ->assertJsonPath('next.tokens', 10)
        ->assertJsonPath('resets_at', CarbonImmutable::parse('2026-12-10 00:00:00')->toAtomString());

    claimAs($user)->assertOk()
        ->assertJsonPath('tokens', 10)
        ->assertJsonPath('bonus_tokens', 0)
        ->assertJsonPath('streak', 1)
        ->assertJsonPath('balance', 10);

    $claim = DailyRewardClaim::query()->sole();
    $transaction = TokenTransaction::query()->where('user_id', $user->id)->sole();
    expect($transaction->type)->toBe(TokenTransaction::TYPE_DAILY_REWARD)
        ->and($transaction->amount)->toBe(10)
        ->and($transaction->reference_type)->toBe(DailyRewardClaim::LEDGER_REFERENCE)
        ->and($transaction->reference_id)->toBe((string) $claim->id)
        ->and($claim->claim_date->toDateString())->toBe('2026-12-09');
    $this->assertActivityLogged('user:daily-reward.claim');

    claimAs($user)->assertStatus(409)
        ->assertJsonPath('errors.0.code', 'DailyRewardException')
        ->assertJsonPath('errors.0.detail', DailyRewardException::ALREADY_CLAIMED);
    statusOf($user)->assertJsonPath('claimed_today', true)->assertJsonPath('can_claim', false)->assertJsonPath('streak', 1);
    expect(resolve(TokenWallet::class)->balance($user))->toBe(10);

    // The next calendar day in the panel's timezone, a new claim.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 00:01:00'));
    claimAs($user)->assertOk()->assertJsonPath('streak', 2)->assertJsonPath('balance', 20);
});

test('the last day of a streak adds the bonus, and a missed day starts the streak again', function (): void {
    $user = claimer();
    pastStreak($user, 6);

    statusOf($user)->assertJsonPath('streak', 6)
        ->assertJsonPath('next.streak_day', 7)
        ->assertJsonPath('next.tokens', 60)
        ->assertJsonPath('next.bonus', true);

    claimAs($user)->assertOk()->assertJsonPath('tokens', 10)->assertJsonPath('bonus_tokens', 50)->assertJsonPath('streak', 7);
    $transaction = TokenTransaction::query()->where('user_id', $user->id)->sole();
    expect($transaction->amount)->toBe(60)
        ->and($transaction->description)->toBe('Daily reward with the 7-day streak bonus');

    // Day 8 starts the next cycle of the streak, without a bonus.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 09:00:00'));
    statusOf($user)->assertJsonPath('next.streak_day', 1)->assertJsonPath('next.bonus', false);
    claimAs($user)->assertOk()->assertJsonPath('bonus_tokens', 0)->assertJsonPath('streak', 8);

    // A missed day (the 11th) breaks the streak.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-12 09:00:00'));
    statusOf($user)->assertJsonPath('streak', 0)->assertJsonPath('next.streak_day', 1);
    claimAs($user)->assertOk()->assertJsonPath('streak', 1);
});

test('a linked Discord or Google account is required unless the admin turns that off', function (): void {
    $user = User::factory()->create();

    statusOf($user)->assertJsonPath('can_claim', false)->assertJsonPath('reason', DailyRewardService::LINK_ACCOUNT);
    claimAs($user)->assertStatus(422)->assertJsonPath('errors.0.detail', DailyRewardService::LINK_ACCOUNT);
    expect(DailyRewardClaim::query()->count())->toBe(0);

    DailyRewardSettings::store(['tokens' => 10, 'streak_days' => 7, 'streak_bonus_tokens' => 50, 'require_linked_account' => false, 'require_customer' => false]);
    claimAs($user)->assertOk();
});

test('the admin can keep daily rewards for players with a server or a purchase', function (): void {
    DailyRewardSettings::store(['tokens' => 10, 'streak_days' => 7, 'streak_bonus_tokens' => 50, 'require_linked_account' => true, 'require_customer' => true]);
    $user = claimer();

    claimAs($user)->assertStatus(422)->assertJsonPath('errors.0.detail', DailyRewardService::CUSTOMERS_ONLY);

    $this->createServerModel(['owner_id' => $user->id]);
    claimAs($user)->assertOk();
});

test('one claim a day per network, whichever account claims', function (): void {
    claimAs(claimer(), '198.51.100.7')->assertOk();

    // Another account on the same /24.
    $alt = claimer();
    statusOf($alt, '198.51.100.200')->assertJsonPath('can_claim', false)->assertJsonPath('reason', DailyRewardException::SHARED_TODAY);
    claimAs($alt, '198.51.100.200')->assertStatus(409)->assertJsonPath('errors.0.detail', DailyRewardException::SHARED_TODAY);

    // An account that signed up from that network, claiming from somewhere else.
    $signedUpThere = claimer();
    $signedUpThere->forceFill(['signup_subnet_hash' => TrialFingerprint::subnet('198.51.100.50')])->save();
    claimAs($signedUpThere, '203.0.113.9')->assertStatus(409);

    // A different network is fine, and so is the same network the next day.
    claimAs(claimer(), '203.0.113.9')->assertOk();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 08:00:00'));
    claimAs($alt, '198.51.100.200')->assertOk();

    expect(DailyRewardClaim::query()->count())->toBe(3)
        ->and(TokenTransaction::query()->where('type', TokenTransaction::TYPE_DAILY_REWARD)->count())->toBe(3);
});

test('a refused claim leaves nothing behind', function (): void {
    claimAs(claimer(), '198.51.100.7')->assertOk();
    $alt = claimer();

    claimAs($alt, '198.51.100.8')->assertStatus(409);

    expect(DailyRewardClaim::query()->where('user_id', $alt->id)->exists())->toBeFalse()
        ->and(TokenTransaction::query()->where('user_id', $alt->id)->exists())->toBeFalse()
        ->and(DailyRewardFingerprint::query()->count())->toBe(2);
});

test('the response never carries the anti-abuse hashes', function (): void {
    $user = claimer();
    claimAs($user)->assertOk();

    $hash = DailyRewardFingerprint::query()->value('hash');
    expect($hash)->toBeString()
        ->and((string) statusOf($user)->getContent())->not->toContain((string) $hash);
});

test('the hashes are pruned the night after the claim', function (): void {
    $user = claimer();
    claimAs($user)->assertOk();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 03:00:00'));
    expect((new DailyRewardFingerprint)->prunable()->count())->toBe(0);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11 03:00:00'));
    expect((new DailyRewardFingerprint)->prunable()->count())->toBe(2);
});

test('nothing can be claimed while daily rewards are off', function (): void {
    Features::instance()->store(['daily-rewards' => false]);
    $user = claimer();

    claimAs($user)->assertNotFound()->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    statusOf($user)->assertNotFound();
    expect(resolve(DailyRewardService::class)->problem($user, '198.51.100.7'))->toBe('Daily rewards are turned off.');
});
