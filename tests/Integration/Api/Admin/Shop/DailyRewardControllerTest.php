<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Admin\Shop\DailyRewardControllerTest;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Models\Billing\DailyRewardClaim;
use Pterodactyl\Models\Setting;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Billing\DailyRewardSettings;
use Pterodactyl\Tests\Integration\Api\Admin\AdminApiIntegrationTestCase;

uses(AdminApiIntegrationTestCase::class);

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:00'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @return array{tokens: int, streak_days: int, streak_bonus_tokens: int, require_linked_account: bool, require_customer: bool} */
function rewardSettings(): array
{
    return ['tokens' => 25, 'streak_days' => 5, 'streak_bonus_tokens' => 100, 'require_linked_account' => false, 'require_customer' => true];
}

test('the defaults are safe until an administrator sets them', function (): void {
    $this->getJson(route('api.admin.shop.daily-rewards'))
        ->assertOk()
        ->assertJsonPath('settings', [
            'tokens' => DailyRewardSettings::DEFAULT_TOKENS,
            'streak_days' => DailyRewardSettings::DEFAULT_STREAK_DAYS,
            'streak_bonus_tokens' => DailyRewardSettings::DEFAULT_STREAK_BONUS,
            'require_linked_account' => true,
            'require_customer' => false,
        ])
        ->assertJsonPath('stats.today', ['claims' => 0, 'tokens' => 0])
        ->assertJsonPath('claims', []);
});

test('updates the settings and logs it', function (): void {
    $this->putJson(route('api.admin.shop.daily-rewards.update'), rewardSettings())
        ->assertOk()
        ->assertExactJson(rewardSettings());

    expect(DailyRewardSettings::toArray())->toBe(rewardSettings())
        ->and(Setting::query()->where('key', 'settings::monoforge:daily-rewards:tokens')->value('value'))->toBe('25');
    $this->assertActivityLogged('admin:shop.daily-rewards.update');
});

test('refuses amounts out of range', function (array $body): void {
    $this->putJson(route('api.admin.shop.daily-rewards.update'), [...rewardSettings(), ...$body])->assertUnprocessable();

    expect(DailyRewardSettings::tokens())->toBe(DailyRewardSettings::DEFAULT_TOKENS);
})->with([
    'no tokens' => [['tokens' => 0]],
    'too many tokens' => [['tokens' => DailyRewardSettings::MAX_TOKENS + 1]],
    'fractional tokens' => [['tokens' => 2.5]],
    'one-day streak' => [['streak_days' => 1]],
    'long streak' => [['streak_days' => 61]],
    'negative bonus' => [['streak_bonus_tokens' => -1]],
    'missing switch' => [['require_customer' => null]],
]);

test('lists the claims and the totals by calendar day', function (): void {
    $player = User::factory()->create(['username' => 'player']);
    DailyRewardClaim::query()->create(['user_id' => $player->id, 'claim_date' => '2026-11-20', 'streak' => 1, 'tokens' => 10, 'bonus_tokens' => 0]);
    DailyRewardClaim::query()->create(['user_id' => $player->id, 'claim_date' => '2026-12-05', 'streak' => 1, 'tokens' => 10, 'bonus_tokens' => 0]);
    DailyRewardClaim::query()->create(['user_id' => $player->id, 'claim_date' => '2026-12-09', 'streak' => 7, 'tokens' => 10, 'bonus_tokens' => 50]);
    DailyRewardClaim::query()->create(['user_id' => null, 'claim_date' => '2026-12-09', 'streak' => 1, 'tokens' => 10, 'bonus_tokens' => 0]);

    $this->getJson(route('api.admin.shop.daily-rewards'))
        ->assertOk()
        ->assertJsonPath('stats.today', ['claims' => 2, 'tokens' => 70])
        ->assertJsonPath('stats.last_7_days', ['claims' => 3, 'tokens' => 80])
        ->assertJsonPath('stats.last_30_days', ['claims' => 4, 'tokens' => 90])
        ->assertJsonCount(4, 'claims')
        ->assertJsonPath('claims.0.user', null)
        ->assertJsonPath('claims.1.user.username', 'player')
        ->assertJsonPath('claims.1.claim_date', '2026-12-09')
        ->assertJsonPath('claims.1.bonus_tokens', 50);
});

test('reading needs the shop read permission and only root administrators change the amounts', function (): void {
    $user = $this->actingAsNonAdmin();
    $this->getJson(route('api.admin.shop.daily-rewards'))->assertForbidden();

    // Not even the shop update permission is enough: the amounts mint tokens.
    Gate::define(Permissions::AdminShopRead->value, fn (User $actor): bool => $actor->is($user));
    Gate::define(Permissions::AdminShopUpdate->value, fn (User $actor): bool => $actor->is($user));
    $this->putJson(route('api.admin.shop.daily-rewards.update'), rewardSettings())->assertForbidden();

    expect(DailyRewardSettings::tokens())->toBe(DailyRewardSettings::DEFAULT_TOKENS);
});
