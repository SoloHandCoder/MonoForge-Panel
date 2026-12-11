<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Http\FeatureRoutesTest;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\TransientToken;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Features\FeatureRegistry;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Pterodactyl\Tests\Traits\Integration\CreatesTestModels;

uses(ClientApiIntegrationTestCase::class, CreatesTestModels::class);

/**
 * Every route each feature guards with `feature:<key>`, as "METHOD uri". A new feature lists
 * its routes here (FeatureRegistry's recipe, step 6).
 *
 * @return array<string, list<string>>
 */
function guardedRoutes(): array
{
    $server = 'api/client/servers/{server}';

    return [
        'friends' => [
            'GET api/client/account/friends',
            'POST api/client/account/friends/requests',
            'POST api/client/account/friends/requests/{friendRequest}/accept',
            'POST api/client/account/friends/requests/{friendRequest}/decline',
            'DELETE api/client/account/friends/requests/{friendRequest}',
            'DELETE api/client/account/friends/{friend}',
        ],
        'permission-templates' => [
            'GET api/client/account/permission-templates',
            'POST api/client/account/permission-templates',
            'PUT api/client/account/permission-templates/{template}',
            'DELETE api/client/account/permission-templates/{template}',
        ],
        'auto-sleep' => [
            "GET {$server}/sleep",
            "POST {$server}/sleep/wake",
            'POST api/public/servers/{slug}/wake',
        ],
        'plugins' => [
            "GET {$server}/plugins",
            "GET {$server}/plugins/search",
            "GET {$server}/plugins/versions",
            "GET {$server}/plugins/installed",
            "POST {$server}/plugins/install",
            "POST {$server}/plugins/installed/update",
            "POST {$server}/plugins/installed/remove",
            "GET {$server}/plugins/install/{installJob}",
            "POST {$server}/plugins/modpack",
            "GET {$server}/plugins/modpack",
        ],
        'modpacks' => [
            "POST {$server}/plugins/modpack",
            "GET {$server}/plugins/modpack",
        ],
        'minecraft-versions' => [
            "GET {$server}/minecraft/versions",
            "POST {$server}/minecraft/versions/install",
            "GET {$server}/minecraft/versions/install/{installJob}",
            "GET {$server}/minecraft/versions/{software}",
        ],
        'minecraft-players' => [
            "GET {$server}/minecraft/players",
            "POST {$server}/minecraft/players/kick",
            "POST {$server}/minecraft/players/{list}",
            "DELETE {$server}/minecraft/players/{list}/{entry}",
        ],
        'schedule-presets' => [
            "GET {$server}/schedules/presets",
            "POST {$server}/schedules/presets",
        ],
        'crash-alerts' => [
            "GET {$server}/alerts",
            "PUT {$server}/alerts",
            "POST {$server}/alerts/test",
            'GET api/client/account/alerts',
            'PUT api/client/account/alerts',
        ],
        'world-transfer' => [
            "GET {$server}/worlds",
            "POST {$server}/worlds/download",
            "POST {$server}/worlds/upload",
            "POST {$server}/worlds/import",
            "GET {$server}/worlds/transfers/{transfer}",
        ],
        'usage-history' => [
            "GET {$server}/usage-history",
        ],
        'shop' => [
            'GET api/client/store/catalog',
            'POST api/client/store/quote',
            'POST api/client/store/purchase',
        ],
        'free-trials' => [
            'POST api/client/store/trial',
        ],
        'coupons' => [
            'POST api/client/account/wallet/coupons',
        ],
        'token-packs' => [
            'GET api/client/store/tokens/packs',
            'POST api/client/store/tokens/checkout',
        ],
        'referrals' => [
            'POST api/admin/shop/referrals/{referral}/approve',
            'POST api/admin/shop/referrals/{referral}/reject',
            'GET api/client/account/referrals',
        ],
        'token-gifts' => [
            'GET api/client/account/wallet/gifts',
            'POST api/client/account/wallet/gifts',
        ],
        'daily-rewards' => [
            'GET api/client/account/daily-reward',
            'POST api/client/account/daily-reward',
        ],
        'support-tickets' => [
            // Admin actions that reach players stay behind the switch.
            'PATCH api/admin/support/tickets/{ticket}',
            'POST api/admin/support/tickets/{ticket}/messages',
            'GET api/client/support/options',
            'GET api/client/support/tickets',
            'POST api/client/support/tickets',
            'GET api/client/support/tickets/{ticket}',
            'POST api/client/support/tickets/{ticket}/messages',
            'POST api/client/support/tickets/{ticket}/close',
            'GET api/client/support/tickets/{ticket}/attachments/{attachment}',
        ],
        'help-center' => [
            'GET help',
            'GET help/{article}',
            'GET api/public/help',
        ],
        'status-page' => [
            'GET status',
            'GET api/public/status',
        ],
        'public-server-pages' => [
            'GET s/{slug}',
            'GET s/{slug}/banner/{file}',
            'GET api/public/servers/{slug}',
            'POST api/public/servers/{slug}/vote',
            'POST api/public/servers/{slug}/wake',
            "GET {$server}/page",
            "PUT {$server}/page",
            "POST {$server}/page/banner",
            "DELETE {$server}/page/banner",
        ],
        'server-discovery' => [
            'GET servers',
            'GET api/public/servers',
        ],
        'server-of-the-week' => [
            'GET api/public/server-of-the-week',
            // Featuring a server tells its owner; the pick and history stay readable.
            'POST api/admin/servers/{server}/page/feature',
        ],
        'sitemap' => [
            'GET sitemap.xml',
        ],
        'ai-assistant' => [
            'GET api/client/assistant',
            'PUT api/client/assistant/pause',
        ],
        'ai-server-assistant' => [
            "GET {$server}/assistant/conversations",
            "POST {$server}/assistant/conversations",
            "GET {$server}/assistant/conversations/{conversation}",
            "POST {$server}/assistant/conversations/{conversation}/messages",
            "POST {$server}/assistant/conversations/{conversation}/tool-calls/{toolCall}/approve",
            "POST {$server}/assistant/conversations/{conversation}/tool-calls/{toolCall}/deny",
            "POST {$server}/assistant/conversations/{conversation}/stop",
            "PUT {$server}/assistant/conversations/{conversation}/approval-mode",
            "DELETE {$server}/assistant/conversations/{conversation}",
        ],
        'ai-admin-assistant' => [
            // The admin chat uses the assistant; its configuration stays reachable.
            'GET api/admin/assistant/conversations',
            'POST api/admin/assistant/conversations',
            'GET api/admin/assistant/conversations/{conversation}',
            'POST api/admin/assistant/conversations/{conversation}/messages',
            'POST api/admin/assistant/conversations/{conversation}/tool-calls/{toolCall}/approve',
            'POST api/admin/assistant/conversations/{conversation}/tool-calls/{toolCall}/deny',
            'POST api/admin/assistant/conversations/{conversation}/stop',
            'PUT api/admin/assistant/conversations/{conversation}/approval-mode',
            'DELETE api/admin/assistant/conversations/{conversation}',
        ],
        'ai-crash-doctor' => [
            "GET {$server}/crash-doctor",
            "POST {$server}/crash-doctor/report",
            "POST {$server}/crash-doctor/diagnose",
            "POST {$server}/crash-doctor/crashes/{crash}/dismiss",
        ],
        'playit-tunnels' => [
            'GET scripts/playit-switch-agent.sh',
        ],
        'game-gateway' => [
            'GET scripts/gateway.sh',
        ],
        'minecraft-entrance' => [
            'GET scripts/mc-router.sh',
            "GET {$server}/network/minecraft-hostname",
            "PUT {$server}/network/minecraft-hostname",
        ],
    ];
}

/**
 * The admin configuration of switchable features: reachable while the feature is off, so an
 * administrator can set it up before turning it on.
 *
 * @return list<string>
 */
function adminConfigRoutes(): array
{
    return [
        'GET api/admin/settings/permission-templates',
        'POST api/admin/settings/permission-templates',
        'PUT api/admin/settings/permission-templates/{permissionTemplate}',
        'DELETE api/admin/settings/permission-templates/{permissionTemplate}',
        'GET api/admin/settings/plugins',
        'PUT api/admin/settings/plugins',
        'GET api/admin/shop/settings',
        'PUT api/admin/shop/settings',
        'GET api/admin/shop/options',
        'GET api/admin/shop/categories',
        'POST api/admin/shop/categories',
        'PUT api/admin/shop/categories/order',
        'PUT api/admin/shop/categories/{category}',
        'DELETE api/admin/shop/categories/{category}',
        'GET api/admin/shop/plans',
        'GET api/admin/shop/plans/{plan}',
        'POST api/admin/shop/plans',
        'PUT api/admin/shop/plans/{plan}',
        'DELETE api/admin/shop/plans/{plan}',
        'GET api/admin/shop/periods',
        'POST api/admin/shop/periods',
        'PUT api/admin/shop/periods/{period}',
        'DELETE api/admin/shop/periods/{period}',
        'GET api/admin/shop/multipliers',
        'POST api/admin/shop/multipliers',
        'PUT api/admin/shop/multipliers/{multiplier}',
        'DELETE api/admin/shop/multipliers/{multiplier}',
        'GET api/admin/shop/nodes',
        'PUT api/admin/shop/nodes/{node}',
        'GET api/admin/shop/addons',
        'POST api/admin/shop/addons',
        'PUT api/admin/shop/addons/{addon}',
        'DELETE api/admin/shop/addons/{addon}',
        'GET api/admin/shop/trials',
        'PUT api/admin/shop/trials',
        'GET api/admin/shop/coupons',
        'GET api/admin/shop/coupons/redemptions',
        'POST api/admin/shop/coupons',
        'PUT api/admin/shop/coupons/{coupon}',
        'DELETE api/admin/shop/coupons/{coupon}',
        'GET api/admin/shop/token-packs',
        'POST api/admin/shop/token-packs',
        'PUT api/admin/shop/token-packs/{tokenPack}',
        'DELETE api/admin/shop/token-packs/{tokenPack}',
        'GET api/admin/shop/referrals',
        'GET api/admin/shop/referrals/settings',
        'PUT api/admin/shop/referrals/settings',
        'GET api/admin/shop/gifts',
        'GET api/admin/shop/gifts/settings',
        'PUT api/admin/shop/gifts/settings',
        'GET api/admin/shop/daily-rewards',
        'PUT api/admin/shop/daily-rewards',
        'GET api/admin/support/summary',
        'GET api/admin/support/options',
        'GET api/admin/support/tickets',
        'GET api/admin/support/tickets/{ticket}',
        'GET api/admin/support/tickets/{ticket}/attachments/{attachment}',
        'GET api/admin/support/canned-replies',
        'POST api/admin/support/canned-replies',
        'PUT api/admin/support/canned-replies/{canned_reply}',
        'DELETE api/admin/support/canned-replies/{canned_reply}',
        'GET api/admin/support/categories',
        'POST api/admin/support/categories',
        'PUT api/admin/support/categories/{support_category}',
        'DELETE api/admin/support/categories/{support_category}',
        'GET api/admin/settings/help',
        'PUT api/admin/settings/help/{article}',
        'DELETE api/admin/settings/help/{article}',
        'GET api/admin/settings/status',
        'PUT api/admin/settings/status',
        'GET api/admin/servers/{server}/page',
        'PUT api/admin/servers/{server}/page/discovery',
        'GET api/admin/server-of-the-week',
        'DELETE api/admin/server-of-the-week',
        'GET api/admin/assistant/providers',
        'POST api/admin/assistant/providers',
        'PUT api/admin/assistant/providers/{provider}',
        'DELETE api/admin/assistant/providers/{provider}',
        'POST api/admin/assistant/providers/{provider}/test',
        'GET api/admin/assistant/settings',
        'PUT api/admin/assistant/settings',
        'GET api/admin/assistant/usage',
        'GET api/admin/nodes/{node}/playit',
        'PUT api/admin/nodes/{node}/playit',
        'POST api/admin/nodes/{node}/playit/test',
        'GET api/admin/nodes/{node}/playit/switch',
        'POST api/admin/nodes/{node}/playit/switch/reconcile',
        'POST api/admin/nodes/{node}/playit/switch',
        'POST api/admin/nodes/{node}/playit/switch/check',
        'POST api/admin/nodes/{node}/playit/switch/token',
        'POST api/admin/nodes/{node}/playit/switch/finish',
        'POST api/admin/nodes/{node}/playit/switch/undo',
        'POST api/admin/nodes/{node}/playit/old-tunnels/remove',
        'POST api/admin/nodes/{node}/playit/old-tunnels/dismiss',
        'GET api/admin/tunnels',
        'POST api/admin/tunnels',
        'POST api/admin/tunnels/import',
        'GET api/admin/tunnels/unlinked',
        'GET api/admin/tunnels/settings',
        'PUT api/admin/tunnels/settings',
        'POST api/admin/tunnels/{tunnel}/retry',
        'POST api/admin/tunnels/{tunnel}/recreate',
        'GET api/admin/nodes/{node}/gateway',
        'PUT api/admin/nodes/{node}/gateway',
        'POST api/admin/nodes/{node}/gateway/check',
        'GET api/admin/nodes/{node}/minecraft-entrance',
        'PUT api/admin/nodes/{node}/minecraft-entrance',
        'POST api/admin/nodes/{node}/minecraft-entrance/proxy-protocol',
        'GET api/admin/maintenance',
        'GET api/admin/maintenance/{maintenance}',
        'POST api/admin/maintenance',
        'PUT api/admin/maintenance/{maintenance}',
        'POST api/admin/maintenance/{maintenance}/end',
        'DELETE api/admin/maintenance/{maintenance}',
    ];
}

/**
 * The feature keys each route's `feature:` middleware names, by "METHOD uri".
 *
 * @return array<string, list<string>>
 */
function routeFeatures(): array
{
    $features = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        $keys = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'feature:')) {
                $keys = [...$keys, ...explode(',', mb_substr($middleware, 8))];
            }
        }

        foreach ($route->methods() as $method) {
            if ($method !== 'HEAD') {
                $features[$method.' '.$route->uri()] = $keys;
            }
        }
    }

    return $features;
}

/** Switches the given features, keeping the rest. */
function switchFeatures(array $switches): void
{
    Features::instance()->store($switches);
}

test('every route of a feature carries its feature middleware', function (): void {
    $routes = routeFeatures();

    foreach (guardedRoutes() as $feature => $list) {
        expect(FeatureRegistry::has($feature))->toBeTrue("{$feature} is not a registered feature");

        foreach ($list as $route) {
            expect(array_key_exists($route, $routes))->toBeTrue("the route {$route} does not exist")
                ->and($routes[$route])->toContain($feature);
        }
    }
});

test('feature middleware only names registered features, and every feature guards at least one route', function (): void {
    $used = [];
    foreach (routeFeatures() as $route => $keys) {
        foreach ($keys as $key) {
            expect(FeatureRegistry::has($key))->toBeTrue("{$route} names the unknown feature {$key}");
            $used[$key] = true;
        }
    }

    // Sign-up and the Discord/Google logins reuse their own guards (EnsureRegistrationIsEnabled and
    // the provider check), which read the same switch; AI web search is a tool, not a route.
    // Maintenance notices ride on the notice feed and the status page, which leave them out while
    // the feature is off (tests/Integration/Maintenance/MaintenanceNoticesTest.php).
    $own = ['sign-up', 'discord-login', 'google-login', 'ai-web-search', 'maintenance-notices'];
    expect(array_values(array_diff(FeatureRegistry::keys(), array_keys($used), $own)))->toBe([]);
});

test('the admin configuration of a feature stays reachable while it is off', function (): void {
    $routes = routeFeatures();

    foreach (adminConfigRoutes() as $route) {
        expect(array_key_exists($route, $routes))->toBeTrue("the route {$route} does not exist")
            ->and($routes[$route])->toBe([], "{$route} is admin configuration and must not depend on a feature");
    }
});

test('routes outside a feature stay reachable: billing, wallet, Tebex payments and webhooks', function (): void {
    $routes = routeFeatures();

    foreach ([
        'GET api/client/subscriptions',
        'POST api/client/subscriptions/{server}/renew',
        'GET api/client/account/wallet',
        'GET api/client/account/wallet/purchases/{checkout}',
        'GET api/admin/shop/tebex',
        'GET api/admin/shop/tebex/payments',
        'POST api/webhooks/tebex',
        'GET api/admin/servers/{server}/subscription',
        'GET api/admin/billing/revenue',
        // While the store is off it lists nothing (and still tells the homepage whether the assistant is on).
        'GET api/public/store/plans',
        'GET api/admin/settings/features',
        'PUT api/admin/settings/features',
    ] as $route) {
        expect(array_key_exists($route, $routes))->toBeTrue("the route {$route} does not exist")
            ->and($routes[$route])->toBe([], "{$route} must not depend on a feature");
    }
});

test('a client route answers 404 with the feature error while it is off, for sessions and API keys', function (): void {
    $user = User::factory()->create();
    $key = ApiKey::factory()->create(['user_id' => $user->id, 'key_type' => ApiKey::TYPE_ACCOUNT]);
    $withKey = ['Authorization' => 'Bearer '.$key->identifier.decrypt($key->token), 'Accept' => 'application/vnd.pterodactyl.v1+json'];

    $this->actingAs($user)->getJson('/api/client/account/friends')->assertOk();

    switchFeatures(['friends' => false]);

    $this->actingAs($user)->getJson('/api/client/account/friends')
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException')
        ->assertJsonPath('errors.0.detail', 'This feature is turned off.');

    $this->app['auth']->forgetGuards();
    $this->withHeaders($withKey)->getJson('/api/client/account/friends')
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');

    switchFeatures(['friends' => true]);

    $this->withHeaders($withKey)->getJson('/api/client/account/friends')->assertOk();
});

test('a server route answers 404 while its feature is off, after the access check', function (): void {
    [$user, $server] = $this->generateTestAccount([Permissions::ScheduleRead->value]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/schedules/presets")->assertOk();

    switchFeatures(['schedule-presets' => false]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/schedules/presets")
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    // Someone without access to the server still gets the usual answer.
    $this->actingAs(User::factory()->create())->getJson("/api/client/servers/{$server->uuid}/schedules/presets")
        ->assertNotFound()
        ->assertJsonMissing(['code' => 'FeatureDisabledException']);
});

test('players are blocked while an administrator can still set the feature up', function (string $feature, string $player, string $admin): void {
    // A panel session (some admin settings refuse API keys).
    $user = User::factory()->create(['root_admin' => true])->withAccessToken(new TransientToken);
    [$method, $uri] = explode(' ', $player, 2);

    switchFeatures([$feature => false]);

    $this->actingAs(User::factory()->create())->json($method, $uri)
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    $this->actingAs($user)->getJson($admin)->assertOk();
})->with([
    'shop' => ['shop', 'GET /api/client/store/catalog', '/api/admin/shop/plans'],
    'AI' => ['ai-assistant', 'GET /api/client/assistant', '/api/admin/assistant/settings'],
    'trials' => ['free-trials', 'POST /api/client/store/trial', '/api/admin/shop/trials'],
    'referrals' => ['referrals', 'GET /api/client/account/referrals', '/api/admin/shop/referrals/settings'],
    'gifts' => ['token-gifts', 'GET /api/client/account/wallet/gifts', '/api/admin/shop/gifts/settings'],
    'daily rewards' => ['daily-rewards', 'POST /api/client/account/daily-reward', '/api/admin/shop/daily-rewards'],
    'status page' => ['status-page', 'GET /api/public/status', '/api/admin/settings/status'],
    'tunnels' => ['playit-tunnels', 'GET /scripts/playit-switch-agent.sh', '/api/admin/tunnels/settings'],
    'support' => ['support-tickets', 'GET /api/client/support/tickets', '/api/admin/support/summary'],
]);

test('admin actions that reach players stay blocked while the feature is off', function (): void {
    $admin = User::factory()->create(['root_admin' => true]);

    switchFeatures(['support-tickets' => false, 'ai-assistant' => true, 'ai-admin-assistant' => false]);

    $this->actingAs($admin)->postJson('/api/admin/support/tickets/1/messages', ['message' => 'Hi'])
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    $this->actingAs($admin)->getJson('/api/admin/assistant/conversations')
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    $this->actingAs($admin)->getJson('/api/admin/assistant/providers')->assertOk();
});

test('a public API route answers 404 while its feature is off', function (): void {
    $this->getJson('/api/public/help')->assertOk();

    switchFeatures(['help-center' => false]);

    $this->getJson('/api/public/help')->assertNotFound()->assertJsonPath('errors.0.code', 'FeatureDisabledException');
});

test('base pages answer 404 while their feature is off', function (): void {
    $this->get('/sitemap.xml')->assertOk();
    $this->get('/scripts/gateway.sh')->assertOk();

    switchFeatures(['sitemap' => false, 'game-gateway' => false, 'server-discovery' => false]);

    $this->get('/sitemap.xml')->assertNotFound();
    $this->get('/scripts/gateway.sh')->assertNotFound();
    $this->get('/servers')->assertNotFound();
});

test('a feature that requires another is off while that one is', function (): void {
    switchFeatures(['shop' => false, 'free-trials' => true]);

    expect(Features::on('free-trials'))->toBeFalse()
        ->and(Features::instance()->switchedOn(FeatureRegistry::get('free-trials')))->toBeTrue();

    $player = User::factory()->create();
    $this->actingAs($player)->postJson('/api/client/store/trial')->assertNotFound();

    switchFeatures(['shop' => true]);

    expect(Features::on('free-trials'))->toBeTrue();
});
