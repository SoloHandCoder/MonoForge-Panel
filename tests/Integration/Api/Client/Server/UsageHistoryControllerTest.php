<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Client\Server\UsageHistoryControllerTest;

use Carbon\CarbonImmutable;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Models\ServerUsageSample;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

uses(ClientApiIntegrationTestCase::class);

beforeEach(fn () => CarbonImmutable::setTestNow('2026-12-09 12:02:31'));

afterEach(fn () => CarbonImmutable::setTestNow());

test('the owner reads the usage history of a range', function (): void {
    [$user, $server] = $this->generateTestAccount();
    ServerUsageSample::query()->create([
        'server_id' => $server->id,
        'resolution' => 60,
        'taken_at' => CarbonImmutable::parse('2026-12-09 11:51:00'),
        'samples' => 1,
        'cpu' => 4120,
        'memory_bytes' => 1_528_823_808,
        'disk_bytes' => 3_435_982_848,
        'rx_bytes' => 3_060_120,
        'tx_bytes' => 614_400,
        'players' => 4,
    ]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/usage-history")
        ->assertOk()
        ->assertExactJson([
            'object' => 'server_usage_history',
            'attributes' => [
                'range' => '24h',
                'bucket_seconds' => 300,
                'from' => '2026-12-08T12:00:00+00:00',
                'to' => '2026-12-09T12:02:31+00:00',
                'points' => [[
                    'at' => '2026-12-09T11:50:00+00:00',
                    'cpu' => 41.2,
                    'memory_bytes' => 1_528_823_808,
                    'disk_bytes' => 3_435_982_848,
                    'network_rx_bytes_per_second' => 51_002,
                    'network_tx_bytes_per_second' => 10_240,
                    'players' => 4,
                ]],
            ],
        ]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/usage-history?range=7d")
        ->assertOk()
        ->assertJsonPath('attributes.range', '7d')
        ->assertJsonPath('attributes.bucket_seconds', 3600)
        ->assertJsonPath('attributes.points.0.at', '2026-12-09T11:00:00+00:00');

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/usage-history?range=30d")
        ->assertOk()
        ->assertJsonPath('attributes.bucket_seconds', 14_400);
});

test('an unknown range is refused', function (): void {
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/usage-history?range=1y")
        ->assertUnprocessable();
});

test('a subuser needs the console connection permission', function (): void {
    [$user, $server] = $this->generateTestAccount([Permissions::WebsocketConnect->value]);
    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/usage-history")->assertOk();

    [$other, $otherServer] = $this->generateTestAccount([Permissions::ControlConsole->value]);
    $this->actingAs($other)->getJson("/api/client/servers/{$otherServer->uuid}/usage-history")->assertForbidden();

    $this->actingAs(User::factory()->create())->getJson("/api/client/servers/{$server->uuid}/usage-history")->assertNotFound();
});

test('the history answers 404 while the feature is off, and comes back with its data', function (): void {
    [$user, $server] = $this->generateTestAccount();
    ServerUsageSample::query()->create([
        'server_id' => $server->id,
        'resolution' => 60,
        'taken_at' => CarbonImmutable::parse('2026-12-09 12:00:00'),
        'samples' => 1,
        'cpu' => 100,
        'memory_bytes' => 1,
        'disk_bytes' => 1,
        'rx_bytes' => 0,
        'tx_bytes' => 0,
    ]);

    Features::instance()->store(['usage-history' => false]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/usage-history")
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');

    Features::instance()->store(['usage-history' => true]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/usage-history")
        ->assertOk()
        ->assertJsonCount(1, 'attributes.points');
});
