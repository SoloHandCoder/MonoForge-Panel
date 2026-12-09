<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Client\FeatureOffBehaviourTest;

use Carbon\CarbonImmutable;
use Pterodactyl\Exceptions\Billing\CouponException;
use Pterodactyl\Models\Billing\ServerSubscription;
use Pterodactyl\Models\Billing\ShopPlan;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Billing\CouponService;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

uses(ClientApiIntegrationTestCase::class);

test('coupons that are off are refused at checkout too, whatever the code', function (): void {
    Features::instance()->store(['coupons' => false]);

    expect(fn () => resolve(CouponService::class)->preview(User::factory()->create(), 'ANYTHING', new ShopPlan, 100))
        ->toThrow(CouponException::class, 'Coupons are turned off.');
});

test('auto-sleep cannot be turned on for a server while the feature is off, but auto-renew still can', function (): void {
    [$user, $server] = $this->generateTestAccount();
    ServerSubscription::query()->create([
        'server_id' => $server->id,
        'user_id' => $user->id,
        'period_days' => 30,
        'price_tokens' => 500,
        'next_renewal_at' => CarbonImmutable::now()->addDays(20),
    ]);

    Features::instance()->store(['auto-sleep' => false]);

    $this->actingAs($user)->patchJson("/api/client/subscriptions/{$server->uuid}", ['auto_sleep' => true])
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');

    $this->actingAs($user)->patchJson("/api/client/subscriptions/{$server->uuid}", ['auto_renew' => false])->assertOk();
});

test('a subuser cannot be invited by picking a friend while friends are off', function (): void {
    [$owner, $server] = $this->generateTestAccount();
    $friend = User::factory()->create();
    $now = now();
    $owner->friends()->attach($friend->id, ['created_at' => $now, 'updated_at' => $now]);
    $friend->friends()->attach($owner->id, ['created_at' => $now, 'updated_at' => $now]);

    Features::instance()->store(['friends' => false]);

    $this->actingAs($owner)->postJson("/api/client/servers/{$server->uuid}/users", ['friend' => $friend->uuid, 'permissions' => ['control.console']])
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');
});
