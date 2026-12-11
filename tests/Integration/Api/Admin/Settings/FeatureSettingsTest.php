<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Admin\Settings\FeatureSettingsTest;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Pterodactyl\Console\Commands\Assistant\DetectCrashesCommand;
use Pterodactyl\Console\Commands\Billing\AutoSleepCommand;
use Pterodactyl\Console\Commands\Billing\PayReferralsCommand;
use Pterodactyl\Console\Commands\Billing\ProcessSubscriptionsCommand;
use Pterodactyl\Console\Commands\MonoForge\PickServerOfTheWeekCommand;
use Pterodactyl\Console\Commands\MonoForge\RefreshServerDiscoveryCommand;
use Pterodactyl\Console\Commands\Server\SampleUsageCommand;
use Pterodactyl\Console\Commands\Status\CheckStatusCommand;
use Pterodactyl\Console\Commands\Tunnels\SyncTunnelsCommand;
use Pterodactyl\Console\Scheduler;
use Pterodactyl\Contracts\Assistant\AssistantTool;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Setting;
use Pterodactyl\Services\Assistant\AssistantSettings;
use Pterodactyl\Services\Assistant\ToolContext;
use Pterodactyl\Services\Assistant\ToolRegistry;
use Pterodactyl\Services\Billing\ReferralSettings;
use Pterodactyl\Services\Billing\ShopSettings;
use Pterodactyl\Services\Billing\TrialSettings;
use Pterodactyl\Services\Features\FeatureRegistry;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Seo\SeoFiles;
use Pterodactyl\Services\Status\StatusPageSettings;
use Pterodactyl\Tests\Integration\Api\Admin\AdminApiIntegrationTestCase;

uses(AdminApiIntegrationTestCase::class);

beforeEach(function (): void {
    config()->set('pterodactyl.load_environment_only', false);
});

test('every feature is listed by group with its switch, effect and warning', function (): void {
    $response = $this->getJson(route('api.admin.settings.features'))->assertOk();

    expect($response->json('groups.*.key'))->toBe(['players', 'servers', 'shop', 'community', 'ai', 'hosting'])
        ->and($response->json('features.*.key'))->toBe(FeatureRegistry::keys());

    $features = collect($response->json('features'))->keyBy('key');
    expect($features['friends'])->toBe([
        'key' => 'friends',
        'label' => 'Friends',
        'description' => 'Players add friends and pick them when they invite a subuser.',
        'group' => 'players',
        'enabled' => true,
        'active' => true,
        'default' => true,
        'requires' => null,
        'reuses_setting' => false,
        'locked' => false,
        'off_warning' => null,
    ])
        ->and($features['shop']['reuses_setting'])->toBeTrue()
        ->and($features['shop']['off_warning'])->toContain('keep renewing')
        ->and($features['free-trials']['requires'])->toBe('shop');
});

test('switching features stores them, logs each change and leaves the others alone', function (): void {
    $this->putJson(route('api.admin.settings.features.update'), [
        'switches' => [['key' => 'friends', 'enabled' => false], ['key' => 'coupons', 'enabled' => true]],
    ])->assertOk()
        ->assertJsonPath('features.'.array_search('friends', FeatureRegistry::keys(), true).'.enabled', false);

    expect(Setting::fetch('settings::monoforge:features:friends'))->toBe('false')
        // Already on (its default): nothing stored, nothing logged.
        ->and(Setting::fetch('settings::monoforge:features:coupons'))->toBeNull()
        ->and(Features::on('friends'))->toBeFalse()
        ->and(Features::on('help-center'))->toBeTrue();

    $log = ActivityLog::query()->where('event', 'admin:feature.update')->sole();
    expect($log->properties->all())->toBe(['feature' => 'Friends', 'state' => 'off']);
});

test('unknown features and missing values are refused', function (array $features): void {
    $this->putJson(route('api.admin.settings.features.update'), ['switches' => $features])->assertUnprocessable();
})->with([
    'unknown key' => [[['key' => 'teleporter', 'enabled' => true]]],
    'no value' => [[['key' => 'friends']]],
    'twice' => [[['key' => 'friends', 'enabled' => true], ['key' => 'friends', 'enabled' => false]]],
    'empty' => [[]],
]);

test('only administrators with the settings permission can read or switch features', function (string $method, string $route): void {
    $this->actingAsNonAdmin();

    $this->assertAccessDeniedJson($this->{$method}(route($route), ['switches' => [['key' => 'friends', 'enabled' => false]]]));
    expect(Features::on('friends'))->toBeTrue();
})->with([['getJson', 'api.admin.settings.features'], ['putJson', 'api.admin.settings.features.update']]);

test('a switch the environment sets is locked', function (): void {
    config()->set('pterodactyl.load_environment_only', true);
    config()->set('monoforge.settings.set_in_env', ['monoforge:auth:registration:enabled']);
    config()->set('monoforge.auth.registration.enabled', false);

    $response = $this->putJson(route('api.admin.settings.features.update'), ['switches' => [['key' => 'sign-up', 'enabled' => true]]])->assertOk();

    expect(collect($response->json('features'))->firstWhere('key', 'sign-up')['locked'])->toBeTrue()
        ->and(Setting::fetch('settings::monoforge:auth:registration:enabled'))->toBeNull()
        ->and(Features::on('sign-up'))->toBeFalse();
});

test('a feature with a setting of its own keeps exactly one switch', function (): void {
    // The feature switch writes the old setting...
    $this->putJson(route('api.admin.settings.features.update'), ['switches' => [
        ['key' => 'shop', 'enabled' => true],
        ['key' => 'free-trials', 'enabled' => true],
        ['key' => 'referrals', 'enabled' => true],
        ['key' => 'status-page', 'enabled' => false],
        ['key' => 'ai-assistant', 'enabled' => true],
        ['key' => 'ai-crash-doctor', 'enabled' => false],
    ]])->assertOk();

    expect(ShopSettings::enabled())->toBeTrue()
        ->and(Setting::fetch('settings::monoforge:shop:enabled'))->toBe('true')
        ->and(TrialSettings::enabled())->toBeTrue()
        ->and(ReferralSettings::enabled())->toBeTrue()
        ->and(StatusPageSettings::enabled())->toBeFalse()
        ->and(AssistantSettings::enabled())->toBeTrue()
        ->and(AssistantSettings::crashDoctorEnabled())->toBeFalse();

    $this->getJson(route('api.admin.shop.settings'))->assertOk()->assertJsonPath('enabled', true);

    // ...and the old settings pages switch the feature.
    ShopSettings::store(['enabled' => false, 'grace_days' => 7, 'low_balance_days' => 3, 'limits' => ['memory' => 0, 'disk' => 0, 'cpu' => 0]]);
    ReferralSettings::store(false, 200, 10);
    StatusPageSettings::save(true, []);

    expect(Features::on('shop'))->toBeFalse()
        ->and(Features::on('free-trials'))->toBeFalse()
        ->and(Features::on('referrals'))->toBeFalse()
        ->and(Features::on('status-page'))->toBeTrue();
});

test('features without a stored switch use their defaults', function (): void {
    // New features that move or give tokens away start off: the owner sets their limits and amounts first.
    $startOff = ['token-gifts', 'daily-rewards'];
    foreach ($startOff as $key) {
        expect(FeatureRegistry::get($key)->default)->toBeFalse()
            ->and(Features::on($key))->toBeFalse();
    }

    foreach (FeatureRegistry::all() as $definition) {
        if (! $definition->reusesSetting()) {
            expect($definition->default)->toBe(! in_array($definition->key, $startOff, true), "{$definition->key} has the wrong default");
        }
    }

    // The switches that already existed keep their old defaults: the store, sign-up and AI stay off until turned on.
    expect(Features::on('shop'))->toBe(config()->boolean('monoforge.shop.enabled'))
        ->and(Features::on('sign-up'))->toBe(config()->boolean('monoforge.auth.registration.enabled'))
        ->and(Features::on('status-page'))->toBeTrue();
});

test('scheduled work of a feature that is off skips', function (string $command, string $feature): void {
    $schedule = new Schedule;
    (new Scheduler)($schedule);
    $event = collect($schedule->events())->first(fn (Event $event): bool => str_contains((string) $event->command, (string) resolve($command)->getName()));

    expect($event)->toBeInstanceOf(Event::class);

    Features::instance()->store([$feature => true]);
    expect($event->filtersPass(resolve(Container::class)))->toBeTrue();

    Features::instance()->store([$feature => false]);
    expect($event->filtersPass(resolve(Container::class)))->toBeFalse();
})->with([
    [AutoSleepCommand::class, 'auto-sleep'],
    [PayReferralsCommand::class, 'referrals'],
    [SyncTunnelsCommand::class, 'playit-tunnels'],
    [CheckStatusCommand::class, 'status-page'],
    [RefreshServerDiscoveryCommand::class, 'server-discovery'],
    [PickServerOfTheWeekCommand::class, 'server-of-the-week'],
    [SampleUsageCommand::class, 'usage-history'],
]);

test('the crash check skips while the crash alerts are off and so is the crash doctor or the server assistant it needs', function (): void {
    $schedule = new Schedule;
    (new Scheduler)($schedule);
    $event = collect($schedule->events())->first(fn (Event $event): bool => str_contains((string) $event->command, (string) resolve(DetectCrashesCommand::class)->getName()));

    Features::instance()->store(['ai-assistant' => true, 'ai-server-assistant' => true, 'ai-crash-doctor' => true, 'crash-alerts' => false]);
    expect($event->filtersPass(resolve(Container::class)))->toBeTrue();

    Features::instance()->store(['ai-server-assistant' => false]);
    expect($event->filtersPass(resolve(Container::class)))->toBeFalse();

    // The crash alerts use the same check.
    Features::instance()->store(['crash-alerts' => true]);
    expect($event->filtersPass(resolve(Container::class)))->toBeTrue();
});

test('billing keeps running while the store is off', function (): void {
    Features::instance()->store(['shop' => false]);

    $schedule = new Schedule;
    (new Scheduler)($schedule);
    $event = collect($schedule->events())->first(fn (Event $event): bool => str_contains((string) $event->command, (string) resolve(ProcessSubscriptionsCommand::class)->getName()));

    expect($event->filtersPass(resolve(Container::class)))->toBeTrue();
});

test('the sitemap and robots.txt leave out the public pages of features that are off', function (): void {
    $seo = resolve(SeoFiles::class);
    $locations = fn (): array => array_map(fn (array $entry): string => parse_url($entry['loc'], PHP_URL_PATH) ?? '', $seo->entries());

    expect($locations())->toContain('/status', '/servers', '/help')
        ->and($seo->robots())->toContain("Allow: /s/\n", "Allow: /help$\n", 'Sitemap: ');

    Features::instance()->store(['status-page' => false, 'server-discovery' => false, 'help-center' => false, 'public-server-pages' => false, 'sitemap' => false]);

    expect($locations())->not->toContain('/status')
        ->not->toContain('/servers')
        ->not->toContain('/help')
        ->and($seo->robots())->not->toContain('Allow: /s/')
        ->not->toContain('Allow: /help')
        ->not->toContain('Allow: /status')
        ->not->toContain('Allow: /servers')
        ->not->toContain('Sitemap: ')
        ->toContain("Allow: /legal/\n", "Disallow: /\n");
});

test('switching a feature rebuilds the cached sitemap', function (): void {
    $seo = resolve(SeoFiles::class);
    expect($seo->sitemap())->toContain('/help');

    $this->putJson(route('api.admin.settings.features.update'), ['switches' => [['key' => 'help-center', 'enabled' => false]]])->assertOk();

    expect($seo->sitemap())->not->toContain('/help');
});

test('the assistant does not offer tools of a feature that is off', function (): void {
    $admin = $this->getAdminUser();
    $names = fn (): array => array_map(fn (AssistantTool $tool): string => $tool->name(), resolve(ToolRegistry::class)->for(ToolContext::SCOPE_ADMIN, new ToolContext($admin, ToolContext::SCOPE_ADMIN)));

    Features::instance()->store(['shop' => true]);
    expect($names())->toContain('shop_overview');

    Features::instance()->store(['shop' => false]);
    expect($names())->not->toContain('shop_overview');
});

test('every page carries the features for the SPA', function (): void {
    Features::instance()->store(['friends' => false]);

    $this->get('/')->assertOk()
        ->assertSee('"features":{', false)
        ->assertSee('"friends":false', false)
        ->assertSee('"help-center":true', false);
});

test('the frontend lists the same features', function (): void {
    $source = (string) file_get_contents(base_path('resources/scripts/features.ts'));
    preg_match('/FEATURE_KEYS = \[(.*?)\] as const/s', $source, $match);
    preg_match_all("/'([a-z0-9-]+)'/", $match[1] ?? '', $keys);

    expect($keys[1])->toBe(FeatureRegistry::keys());
});
