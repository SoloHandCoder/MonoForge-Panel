<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Admin\Shop\TokenGiftAdminTest;

use Pterodactyl\Models\Billing\TokenGift;
use Pterodactyl\Models\Billing\TokenTransaction;
use Pterodactyl\Models\Setting;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Billing\GiftSettings;
use Pterodactyl\Services\Billing\TokenGiftService;
use Pterodactyl\Services\Billing\TokenWallet;
use Pterodactyl\Tests\Integration\Api\Admin\AdminApiIntegrationTestCase;

uses(AdminApiIntegrationTestCase::class);

/** @return array<string, int|bool> */
function giftSettings(array $overrides = []): array
{
    return [
        'min_tokens' => 5,
        'max_tokens' => 800,
        'daily_tokens' => 0,
        'daily_gifts' => 10,
        'daily_received_tokens' => 4000,
        'min_account_age_days' => 14,
        'friends_only' => true,
        'block_same_network' => false,
        ...$overrides,
    ];
}

test('the gift settings start at their defaults', function (): void {
    $this->getJson('/api/admin/shop/gifts/settings')
        ->assertOk()
        ->assertExactJson([
            'min_tokens' => GiftSettings::DEFAULT_MIN_TOKENS,
            'max_tokens' => GiftSettings::DEFAULT_MAX_TOKENS,
            'daily_tokens' => GiftSettings::DEFAULT_DAILY_TOKENS,
            'daily_gifts' => GiftSettings::DEFAULT_DAILY_GIFTS,
            'daily_received_tokens' => GiftSettings::DEFAULT_DAILY_RECEIVED_TOKENS,
            'min_account_age_days' => GiftSettings::DEFAULT_MIN_ACCOUNT_AGE_DAYS,
            'friends_only' => false,
            'block_same_network' => true,
        ]);
});

test('a root administrator saves the gift settings and the change is logged', function (): void {
    $this->putJson('/api/admin/shop/gifts/settings', giftSettings())
        ->assertOk()
        ->assertExactJson(giftSettings());

    expect(Setting::fetch('settings::monoforge:gifts:max_tokens'))->toBe('800')
        ->and(GiftSettings::friendsOnly())->toBeTrue()
        ->and(GiftSettings::dailyTokens())->toBe(0);
    $this->assertActivityLogged('admin:shop.gifts.update');
});

test('invalid gift settings are refused', function (array $overrides): void {
    $this->putJson('/api/admin/shop/gifts/settings', giftSettings($overrides))->assertUnprocessable();

    expect(Setting::fetch('settings::monoforge:gifts:max_tokens'))->toBeNull();
})->with([
    'minimum above maximum' => [['min_tokens' => 900, 'max_tokens' => 800]],
    'no maximum' => [['max_tokens' => 0]],
    'negative daily limit' => [['daily_tokens' => -1]],
    'too many gifts' => [['daily_gifts' => GiftSettings::MAX_DAILY_GIFTS + 1]],
    'account age' => [['min_account_age_days' => 366]],
    'not a switch' => [['friends_only' => 'maybe']],
]);

test('only root administrators change the gift settings', function (): void {
    $this->actingAsNonAdmin();

    $this->assertAccessDeniedJson($this->putJson('/api/admin/shop/gifts/settings', giftSettings()));
    $this->assertAccessDeniedJson($this->getJson('/api/admin/shop/gifts'));
});

test('the gift log lists every gift, newest first, and filters by user', function (): void {
    $wallet = resolve(TokenWallet::class);
    $sam = User::factory()->create(['username' => 'sam', 'created_at' => now()->subMonth()]);
    $alex = User::factory()->create(['username' => 'alex', 'created_at' => now()->subMonth()]);
    $kim = User::factory()->create(['username' => 'kim', 'created_at' => now()->subMonth()]);
    $wallet->credit($sam, 1000, TokenTransaction::TYPE_PURCHASE, 'Token pack');
    $wallet->credit($kim, 1000, TokenTransaction::TYPE_PURCHASE, 'Token pack');

    $gifts = resolve(TokenGiftService::class);
    $gifts->send($sam, 'alex', 100, 'Thanks!', 'admin-log-a-0123456789', null);
    $gifts->send($kim, 'sam', 50, null, 'admin-log-b-0123456789', null);

    $alex->delete();

    $this->getJson('/api/admin/shop/gifts')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.sender.username', 'kim')
        ->assertJsonPath('data.0.recipient.email', $sam->email)
        ->assertJsonPath('data.1.recipient', ['id' => null, 'username' => 'alex', 'email' => null])
        ->assertJsonPath('data.1.message', 'Thanks!')
        ->assertJsonPath('data.1.tokens', 100);

    $this->getJson('/api/admin/shop/gifts?user='.$kim->id)->assertOk()->assertJsonPath('meta.total', 1);
    expect(TokenGift::query()->count())->toBe(2);
});
