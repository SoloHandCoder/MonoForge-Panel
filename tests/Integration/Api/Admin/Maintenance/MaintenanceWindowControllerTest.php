<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Admin\Maintenance\MaintenanceWindowControllerTest;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\MaintenanceWindow;
use Pterodactyl\Models\Node;
use Pterodactyl\Services\Status\PublicStatusService;
use Pterodactyl\Tests\Integration\Api\Admin\AdminApiIntegrationTestCase;

uses(AdminApiIntegrationTestCase::class);

dataset('maintenanceEndpoints', fn (): array => [
    ['getJson', 'api.admin.maintenance'],
    ['getJson', 'api.admin.maintenance.view'],
    ['postJson', 'api.admin.maintenance.store'],
    ['putJson', 'api.admin.maintenance.update'],
    ['postJson', 'api.admin.maintenance.end'],
    ['deleteJson', 'api.admin.maintenance.delete'],
]);

/** @return array<string, mixed> */
function windowInput(array $overrides = []): array
{
    return [
        'title' => 'Hardware upgrade',
        'message' => 'Servers are offline for about an hour.',
        'scope' => 'panel',
        'starts_at' => now()->addHours(2)->toAtomString(),
        'ends_at' => now()->addHours(3)->toAtomString(),
        'in_game_warnings' => true,
        ...$overrides,
    ];
}

test('lists maintenance windows with their status, latest start first', function (): void {
    MaintenanceWindow::factory()->create(['title' => 'Later']);
    MaintenanceWindow::factory()->create(['title' => 'Now', 'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHour()]);
    MaintenanceWindow::factory()->create(['title' => 'Over', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);

    $response = $this->getJson(route('api.admin.maintenance'))->assertOk();

    $response->assertJsonPath('object', 'list')->assertJsonPath('data.0.object', MaintenanceWindow::RESOURCE_NAME);
    expect(collect($response->json('data'))->pluck('attributes.status', 'attributes.title')->all())
        ->toBe(['Later' => 'planned', 'Now' => 'in_progress', 'Over' => 'ended']);
});

test('creates a node window, clears the cached windows and the status page, and logs it', function (): void {
    $node = Node::factory()->create(['name' => 'Alpha', 'location_id' => Location::factory()->create()->id]);
    Cache::put(MaintenanceWindow::CACHE_KEY, 'stale', 60);
    Cache::put(PublicStatusService::CACHE_KEY, ['stale' => true], 60);

    $response = $this->postJson(route('api.admin.maintenance.store'), windowInput(['scope' => 'nodes', 'nodes' => [$node->id]]));

    $response->assertStatus(Response::HTTP_CREATED)
        ->assertJsonPath('attributes.scope', 'nodes')
        ->assertJsonPath('attributes.status', 'planned')
        ->assertJsonPath('attributes.in_game_warnings', true)
        ->assertJsonPath('attributes.warned_minutes', null)
        ->assertJsonPath('attributes.nodes.0.id', $node->id)
        ->assertJsonPath('attributes.nodes.0.name', 'Alpha');
    expect(MaintenanceWindow::query()->sole()->nodeIds())->toBe([$node->id])
        ->and(Cache::has(MaintenanceWindow::CACHE_KEY))->toBeFalse()
        ->and(Cache::has(PublicStatusService::CACHE_KEY))->toBeFalse();
    $this->assertActivityLogged('admin:maintenance.create');
});

test('a panel-wide window takes no nodes', function (): void {
    $node = Node::factory()->create(['location_id' => Location::factory()->create()->id]);

    $this->postJson(route('api.admin.maintenance.store'), windowInput(['nodes' => [$node->id]]))->assertCreated()
        ->assertJsonCount(0, 'attributes.nodes');
});

test('rejects a window without nodes, backwards, already over or longer than two weeks', function (array $input, array $fields): void {
    $response = $this->postJson(route('api.admin.maintenance.store'), windowInput($input))->assertUnprocessable();

    expect(collect($response->json('errors'))->pluck('meta.source_field')->unique()->sort()->values()->all())->toBe($fields);
    expect(MaintenanceWindow::query()->count())->toBe(0);
})->with([
    'nodes scope without nodes' => [['scope' => 'nodes'], ['nodes']],
    'unknown node' => [['scope' => 'nodes', 'nodes' => [999999]], ['nodes.0']],
    'unknown scope' => [['scope' => 'everything'], ['scope']],
    'ends before it starts' => [['starts_at' => now()->addHours(3)->toAtomString(), 'ends_at' => now()->addHours(2)->toAtomString()], ['ends_at']],
    'already over' => [['starts_at' => now()->subHours(3)->toAtomString(), 'ends_at' => now()->subHours(2)->toAtomString()], ['ends_at']],
    'too long' => [['ends_at' => now()->addDays(20)->toAtomString()], ['ends_at']],
]);

test('moving the start sends the in-game warnings again and shows a dismissed banner again', function (): void {
    $window = MaintenanceWindow::factory()->create(['in_game_warnings' => true]);
    MaintenanceWindow::query()->whereKey($window->id)->update(['warned_minutes' => 30, 'updated_at' => now()->subDay()]);
    $before = $window->refresh()->updated_at;

    $this->putJson(route('api.admin.maintenance.update', ['maintenance' => $window->id]), windowInput([
        'title' => 'Moved',
        'starts_at' => now()->addHours(5)->toAtomString(),
        'ends_at' => now()->addHours(6)->toAtomString(),
    ]))->assertOk()->assertJsonPath('attributes.title', 'Moved')->assertJsonPath('attributes.warned_minutes', null);

    $window->refresh();
    expect($window->warned_minutes)->toBeNull()
        ->and($window->updated_at?->greaterThan($before))->toBeTrue();
    $this->assertActivityLogged('admin:maintenance.update');
});

test('an edit that keeps the start keeps the warnings already sent', function (): void {
    $window = MaintenanceWindow::factory()->create(['in_game_warnings' => true]);
    $window->forceFill(['warned_minutes' => 30])->save();

    $this->putJson(route('api.admin.maintenance.update', ['maintenance' => $window->id]), windowInput([
        'title' => 'Typo fixed',
        'starts_at' => $window->starts_at->toAtomString(),
        'ends_at' => $window->ends_at->toAtomString(),
    ]))->assertOk();

    expect($window->refresh()->warned_minutes)->toBe(30);
});

test('ending a window in progress ends it now, and ending a planned one calls it off', function (): void {
    $running = MaintenanceWindow::factory()->create(['starts_at' => now()->subMinutes(10), 'ends_at' => now()->addHour()]);
    $planned = MaintenanceWindow::factory()->create();

    $this->postJson(route('api.admin.maintenance.end', ['maintenance' => $running->id]))->assertOk()->assertJsonPath('attributes.status', 'ended');
    $this->postJson(route('api.admin.maintenance.end', ['maintenance' => $planned->id]))->assertOk()->assertJsonPath('attributes.status', 'ended');

    expect($running->refresh()->starts_at->lessThan(now()->subMinutes(9)))->toBeTrue()
        ->and($running->ends_at->lessThanOrEqualTo(now()))->toBeTrue()
        ->and($planned->refresh()->starts_at->lessThanOrEqualTo(now()))->toBeTrue()
        ->and(MaintenanceWindow::unended())->toHaveCount(0);
    $this->assertActivityLogged('admin:maintenance.end');
});

test('deletes a window', function (): void {
    $window = MaintenanceWindow::factory()->create();

    $this->deleteJson(route('api.admin.maintenance.delete', ['maintenance' => $window->id]))->assertNoContent();

    $this->assertDatabaseMissing('maintenance_windows', ['id' => $window->id]);
    $this->assertActivityLogged('admin:maintenance.delete');
});

test('non admins are forbidden', function (string $method, string $routeName): void {
    $window = MaintenanceWindow::factory()->create();
    $this->actingAsNonAdmin();

    $response = $this->{$method}(route($routeName, ['maintenance' => $window->id]), windowInput(['title' => 'Nope']));

    $this->assertAccessDeniedJson($response);
    $this->assertDatabaseHas('maintenance_windows', ['id' => $window->id, 'title' => $window->title]);
})->with('maintenanceEndpoints');
