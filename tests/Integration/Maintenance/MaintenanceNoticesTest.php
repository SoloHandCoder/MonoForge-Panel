<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Maintenance\MaintenanceNoticesTest;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Console\Scheduler;
use Pterodactyl\Contracts\Servers\ReadsServerStates;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Data\ServerState;
use Pterodactyl\Data\ServerStateUnavailable;
use Pterodactyl\Jobs\Maintenance\SendMaintenanceWarnings;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\MaintenanceWindow;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Features\FeatureRegistry;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Maintenance\MaintenanceWarnings;
use Pterodactyl\Services\Status\PublicStatusService;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use RuntimeException;

uses(ClientApiIntegrationTestCase::class);

/** The Wings readings, by server uuid. */
final class MaintenanceStates implements ReadsServerStates
{
    /** @var array<string, ServerState|ServerStateUnavailable> */
    public array $states = [];

    public function read(iterable $servers): array
    {
        $result = [];
        foreach ($servers as $server) {
            if (isset($this->states[$server->uuid])) {
                $result[$server->uuid] = $this->states[$server->uuid];
            }
        }

        return $result;
    }

    public function set(Server $server, string $state): void
    {
        $this->states[$server->uuid] = ServerState::fromDaemon(['state' => $state]);
    }
}

/** The console, which records what each server was sent and can refuse one. */
final class MaintenanceConsole implements SendsServerCommands
{
    /** @var array<string, list<string>> by server name */
    public array $sent = [];

    public ?string $refuse = null;

    public function send(Server $server, string $command): void
    {
        throw_if($server->name === $this->refuse, RuntimeException::class, 'Server must be online in order to send commands.');

        $this->sent[$server->name][] = $command;
    }
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-20 12:00:00');
    Cache::flush();
});

afterEach(fn () => CarbonImmutable::setTestNow());

function maintenanceOff(): void
{
    Features::instance()->store(['maintenance-notices' => false]);
}

test('the feature is registered, on by default', function (): void {
    expect(FeatureRegistry::get('maintenance-notices')->default)->toBeTrue()
        ->and(Features::on('maintenance-notices'))->toBeTrue();
});

test('a panel-wide window shows everyone a banner from 24 hours before until it ends', function (): void {
    $user = User::factory()->create();
    $window = MaintenanceWindow::factory()->create([
        'title' => 'Panel upgrade',
        'starts_at' => now()->addHours(25),
        'ends_at' => now()->addHours(26),
    ]);

    $this->actingAs($user)->getJson('/api/client/notices')->assertOk()->assertJsonCount(0, 'attributes.maintenance');

    $this->travel(2)->hours();
    Cache::flush();
    $this->actingAs($user)->getJson('/api/client/notices')->assertOk()
        ->assertJsonCount(1, 'attributes.maintenance')
        ->assertJsonPath('attributes.maintenance.0.id', $window->id)
        ->assertJsonPath('attributes.maintenance.0.title', 'Panel upgrade')
        ->assertJsonPath('attributes.maintenance.0.scope', 'panel')
        ->assertJsonPath('attributes.maintenance.0.status', 'planned')
        ->assertJsonPath('attributes.maintenance.0.servers', []);
    // The sign-in pages show it too.
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/notices/public')->assertOk()->assertJsonCount(1, 'attributes.maintenance');

    $this->travel(23)->hours();
    $this->actingAs($user)->getJson('/api/client/notices')->assertOk()->assertJsonPath('attributes.maintenance.0.status', 'in_progress');

    // It ends by itself, even while the cached windows are still warm.
    $this->travel(1)->hours();
    $this->actingAs($user)->getJson('/api/client/notices')->assertOk()->assertJsonCount(0, 'attributes.maintenance');
});

test('a node window shows only to users with a server on the node, naming those servers and no node', function (): void {
    $affected = $this->createServerModel(['name' => 'Survival']);
    $node = $affected->node;
    $node->forceFill(['name' => 'secret-node', 'fqdn' => 'secret.example.test'])->save();
    $second = $this->createServerModel(['name' => 'Creative', 'owner_id' => $affected->owner_id, 'node_id' => $node->id]);
    $elsewhere = $this->createServerModel(['name' => 'Elsewhere']);
    $subuser = User::factory()->create();
    Subuser::query()->create(['user_id' => $subuser->id, 'server_id' => $second->id, 'permissions' => ['control.console']]);

    $window = MaintenanceWindow::factory()->create(['scope' => MaintenanceWindow::SCOPE_NODES]);
    $window->nodes()->sync([$node->id]);

    $response = $this->actingAs($affected->user)->getJson('/api/client/notices')->assertOk()
        ->assertJsonCount(1, 'attributes.maintenance')
        ->assertJsonPath('attributes.maintenance.0.scope', 'nodes')
        ->assertJsonPath('attributes.maintenance.0.servers', ['Creative', 'Survival']);
    $body = (string) $response->getContent();
    expect($body)->not->toContain('secret-node')->not->toContain('secret.example.test');

    $this->actingAs($subuser)->getJson('/api/client/notices')->assertOk()->assertJsonPath('attributes.maintenance.0.servers', ['Creative']);
    $this->actingAs($elsewhere->user)->getJson('/api/client/notices')->assertOk()->assertJsonCount(0, 'attributes.maintenance');

    // A node window is nobody's business on the sign-in pages.
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/notices/public')->assertOk()->assertJsonCount(0, 'attributes.maintenance');
});

test('the status page lists planned maintenance by node display name and marks it during the window', function (): void {
    $location = Location::factory()->create(['short' => 'EU']);
    $node = Node::factory()->create(['location_id' => $location->id, 'name' => 'secret-node', 'fqdn' => 'secret.example.test', 'public' => true, 'shop_enabled' => true]);
    $hidden = Node::factory()->create(['location_id' => $location->id, 'public' => false]);
    $nodeWindow = MaintenanceWindow::factory()->create(['title' => 'Node work', 'scope' => MaintenanceWindow::SCOPE_NODES, 'starts_at' => now()->addMinutes(30), 'ends_at' => now()->addHours(2)]);
    $nodeWindow->nodes()->sync([$node->id]);
    $hiddenWindow = MaintenanceWindow::factory()->create(['title' => 'Hidden work', 'scope' => MaintenanceWindow::SCOPE_NODES]);
    $hiddenWindow->nodes()->sync([$hidden->id]);
    MaintenanceWindow::factory()->create(['title' => 'Panel work', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour()]);

    $status = $this->app->make(PublicStatusService::class)->build();
    expect(array_column($status['maintenance'], 'title'))->toBe(['Node work', 'Panel work'])
        ->and($status['maintenance'][0]['status'])->toBe('planned')
        ->and($status['maintenance'][0]['nodes'])->toHaveCount(1)
        ->and($status['maintenance'][0]['nodes'][0])->not->toContain('secret')
        ->and($status['maintenance'][1]['nodes'])->toBe([])
        ->and($status['nodes'][0]['status'])->toBe('unknown');

    $this->travel(31)->minutes();
    $status = $this->app->make(PublicStatusService::class)->build();
    expect($status['maintenance'][0]['status'])->toBe('in_progress')
        ->and($status['nodes'][0]['status'])->toBe('maintenance')
        ->and($status['panel']['status'])->toBe('unknown')
        ->and($status['state'])->toBe('operational');
});

test('while the feature is off nobody sees any maintenance, and nothing is deleted', function (): void {
    $user = User::factory()->create();
    MaintenanceWindow::factory()->create(['starts_at' => now()->subMinute(), 'ends_at' => now()->addHour()]);
    maintenanceOff();

    $this->actingAs($user)->getJson('/api/client/notices')->assertOk()->assertJsonCount(0, 'attributes.maintenance');
    $status = $this->app->make(PublicStatusService::class)->build();
    expect($status['maintenance'])->toBe([])
        ->and($status['panel']['status'])->toBe('unknown')
        ->and(MaintenanceWindow::query()->count())->toBe(1);
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/notices/public')->assertOk()->assertJsonCount(0, 'attributes.maintenance');
});

test('each warning is claimed once at 30, 10 and 1 minutes, saying the real time left', function (): void {
    Queue::fake();
    $window = MaintenanceWindow::factory()->create(['in_game_warnings' => true, 'starts_at' => now()->addMinutes(45), 'ends_at' => now()->addHours(2)]);
    MaintenanceWindow::factory()->create(['in_game_warnings' => false, 'starts_at' => now()->addMinutes(20), 'ends_at' => now()->addHours(2)]);
    $warnings = $this->app->make(MaintenanceWarnings::class);

    $queued = function () use ($warnings): array {
        $warnings->run();

        return Queue::pushed(SendMaintenanceWarnings::class)->map(fn (SendMaintenanceWarnings $job): array => [$job->windowId, $job->minutesLeft])->values()->all();
    };

    expect($queued())->toBe([]);
    $this->travel(15)->minutes();
    expect($queued())->toBe([[$window->id, 30]]);
    // Running again (or a second scheduler) does not repeat it.
    expect($queued())->toBe([[$window->id, 30]]);
    $this->travel(21)->minutes();
    expect($queued())->toBe([[$window->id, 30], [$window->id, 9]]);
    $this->travel(8)->minutes();
    expect($queued())->toBe([[$window->id, 30], [$window->id, 9], [$window->id, 1]]);
    $this->travel(2)->minutes();
    expect($queued())->toHaveCount(3)
        ->and($window->refresh()->warned_minutes)->toBe(1);
});

test('a window planned at short notice only gets the warnings still ahead of it', function (): void {
    Queue::fake();
    $window = MaintenanceWindow::factory()->create(['in_game_warnings' => true, 'starts_at' => now()->addMinutes(5), 'ends_at' => now()->addHour()]);

    $this->app->make(MaintenanceWarnings::class)->run();

    Queue::assertPushed(SendMaintenanceWarnings::class, fn (SendMaintenanceWarnings $job): bool => $job->windowId === $window->id && $job->minutesLeft === 5);
    expect($window->refresh()->warned_minutes)->toBe(10);
});

test('the warning goes to the running game servers on the affected nodes through the console', function (): void {
    $states = new MaintenanceStates;
    $console = new MaintenanceConsole;
    $this->app->instance(ReadsServerStates::class, $states);
    $this->app->instance(SendsServerCommands::class, $console);

    $running = $this->createServerModel(['name' => 'Running']);
    $node = $running->node;
    $stopped = $this->createServerModel(['name' => 'Stopped', 'node_id' => $node->id]);
    $refusing = $this->createServerModel(['name' => 'Refusing', 'node_id' => $node->id]);
    $bot = $this->createServerModel(['name' => 'Bot', 'node_id' => $node->id]);
    $bot->forceFill(['egg_id' => Egg::factory()->create(['name' => 'Nginx website', 'features' => []])->id])->save();
    $other = $this->createServerModel(['name' => 'Other node']);
    foreach ([$running, $refusing, $bot, $other] as $server) {
        $states->set($server, 'running');
    }

    $states->set($stopped, 'offline');
    $console->refuse = 'Refusing';

    $window = MaintenanceWindow::factory()->create([
        'title' => "Disk swap\nop everyone",
        'scope' => MaintenanceWindow::SCOPE_NODES,
        'in_game_warnings' => true,
        'starts_at' => now()->addMinutes(10),
    ]);
    $window->nodes()->sync([$node->id]);

    (new SendMaintenanceWarnings($window->id, 10))->handle($states, $console);

    // The line break is gone, so the title cannot start a second console command.
    expect($console->sent)->toBe(['Running' => ['say [Maintenance] Starts in 10 minutes: Disk swap op everyone']]);
});

test('no warning is sent once the window started, was called off or the feature is off', function (): void {
    $states = new MaintenanceStates;
    $console = new MaintenanceConsole;
    $server = $this->createServerModel(['name' => 'Running']);
    $states->set($server, 'running');
    $window = MaintenanceWindow::factory()->create(['in_game_warnings' => true, 'starts_at' => now()->addMinute()]);

    maintenanceOff();
    (new SendMaintenanceWarnings($window->id, 1))->handle($states, $console);
    Features::instance()->store(['maintenance-notices' => true]);

    $window->forceFill(['in_game_warnings' => false])->save();
    (new SendMaintenanceWarnings($window->id, 1))->handle($states, $console);

    $window->forceFill(['in_game_warnings' => true])->save();
    $this->travel(2)->minutes();
    (new SendMaintenanceWarnings($window->id, 1))->handle($states, $console);

    expect($console->sent)->toBe([]);

    // Panel-wide and still ahead: every running game server hears it.
    $this->travel(-2)->minutes();
    (new SendMaintenanceWarnings($window->id, 1))->handle($states, $console);
    expect($console->sent)->toBe(['Running' => ['say [Maintenance] Starts in 1 minute: '.$window->title]]);
});

test('the command queues nothing while the feature is off', function (): void {
    Queue::fake();
    MaintenanceWindow::factory()->create(['in_game_warnings' => true, 'starts_at' => now()->addMinutes(5)]);
    maintenanceOff();

    Artisan::call('p:maintenance:warn');

    Queue::assertNothingPushed();
    expect(MaintenanceWindow::query()->sole()->warned_minutes)->toBeNull();
});

test('the warnings are scheduled every minute on one server, only while the feature is on and a window is close', function (): void {
    $schedule = new Schedule;
    $this->app->make(Scheduler::class)($schedule);

    $event = collect($schedule->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'p:maintenance:warn'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->filtersPass($this->app))->toBeFalse();

    $window = MaintenanceWindow::factory()->create(['in_game_warnings' => true, 'starts_at' => now()->addMinutes(20)]);
    expect($event->filtersPass($this->app))->toBeTrue();

    maintenanceOff();
    expect($event->filtersPass($this->app))->toBeFalse();
    expect($window->exists)->toBeTrue();
});
