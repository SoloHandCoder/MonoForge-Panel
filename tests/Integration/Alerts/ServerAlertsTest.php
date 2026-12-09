<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Alerts\ServerAlertsTest;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Console\Commands\Assistant\DetectCrashesCommand;
use Pterodactyl\Console\Scheduler;
use Pterodactyl\Contracts\Servers\ReadsServerStates;
use Pterodactyl\Data\ServerState;
use Pterodactyl\Data\ServerStateUnavailable;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Jobs\Alerts\SendServerAlert;
use Pterodactyl\Models\Alerts\ServerAlertIncident;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerCrash;
use Pterodactyl\Services\Alerts\ServerAlerts;
use Pterodactyl\Services\Assistant\CrashDoctor\CrashDetector;
use Pterodactyl\Services\Assistant\CrashDoctor\CrashRecorder;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Tests\Support\Fakes\FakeDaemonServer;

uses(IntegrationTestCase::class);
uses(DatabaseTransactions::class);

/** The Wings readings the detector gets, by server uuid. */
final class AlertStates implements ReadsServerStates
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

    public function set(Server $server, string $state, int $uptimeSeconds = 0): void
    {
        $this->states[$server->uuid] = ServerState::fromDaemon(['state' => $state, 'utilization' => ['uptime' => $uptimeSeconds * 1000]]);
    }
}

beforeEach(function (): void {
    // The crash doctor is off (the assistant is off by default): the alerts run the detector alone.
    config()->set('monoforge.ai.enabled', false);
    CarbonImmutable::setTestNow('2026-11-20 12:00:00');
    Queue::fake();

    $this->states = new AlertStates;
    $this->app->instance(ReadsServerStates::class, $this->states);
    $this->wings = new FakeDaemonServer;
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** Runs the detector after $seconds more seconds. */
function runLater(int $seconds = 60): array
{
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));

    return resolve(CrashDetector::class)->run();
}

/** A running server that crashes and stays offline past the grace. */
function crash(object $test, Server $server, int $uptime = 3600): void
{
    $test->states->set($server, 'running', $uptime);
    runLater(0);
    $test->states->set($server, 'offline');
    runLater();
    runLater(CrashDetector::GRACE_SECONDS + 10);
}

function dispatchedAlerts(): array
{
    return Queue::pushed(SendServerAlert::class)->map(fn (SendServerAlert $job): array => [$job->incidentId, $job->type])->values()->all();
}

test('the feature is registered, on by default', function (): void {
    expect(Features::on('crash-alerts'))->toBeTrue()
        ->and(CrashDetector::active())->toBeTrue();
});

test('a crash opens one incident and alerts once, even when it crashes again while down', function (): void {
    $server = $this->createServerModel();
    crash($this, $server);

    $incident = ServerAlertIncident::query()->sole();
    expect($incident->server_id)->toBe($server->id)
        ->and($incident->kind)->toBe('crashed')
        ->and($incident->alerted)->toBeTrue()
        ->and($incident->resolved_at)->toBeNull()
        ->and($incident->server_crash_id)->toBe(ServerCrash::query()->sole()->id)
        // Only the crash doctor reads the console; the alerts alone spare Wings the call.
        ->and(ServerCrash::query()->sole()->console)->toBeNull()
        ->and(dispatchedAlerts())->toBe([[$incident->id, 'down']]);

    // It starts and crashes again before it ran steadily: still the same incident, nothing sent.
    $this->states->set($server, 'running', 30);
    runLater(CrashRecorder::DEDUPE_MINUTES * 60);
    crash($this, $server, 60);

    expect(ServerAlertIncident::query()->count())->toBe(1)
        ->and(dispatchedAlerts())->toHaveCount(1);
});

test('the console and the detector reporting the same crash alert once', function (): void {
    $server = $this->createServerModel();
    $recorder = resolve(CrashRecorder::class);

    $recorder->record($server, 'crashed', ServerCrash::SOURCE_CONSOLE);
    $recorder->record($server, 'crashed', ServerCrash::SOURCE_SCHEDULER);

    expect(ServerAlertIncident::query()->count())->toBe(1)
        ->and(dispatchedAlerts())->toHaveCount(1);
});

test('a server that runs steadily again is back online, once', function (): void {
    $server = $this->createServerModel();
    crash($this, $server);
    $incident = ServerAlertIncident::query()->sole();

    // Up, but not long enough yet.
    $this->states->set($server, 'running', ServerAlerts::STABLE_SECONDS - 60);
    runLater();
    expect($incident->fresh()->resolved_at)->toBeNull();

    $this->states->set($server, 'running', ServerAlerts::STABLE_SECONDS + 10);
    runLater();
    expect($incident->fresh()->resolved_at?->toDateTimeString())->toBe(CarbonImmutable::now()->toDateTimeString())
        ->and(dispatchedAlerts())->toBe([[$incident->id, 'down'], [$incident->id, 'up']]);

    runLater();
    expect(dispatchedAlerts())->toHaveCount(2);

    // A later crash is a new incident with its own alert.
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(CrashRecorder::DEDUPE_MINUTES + 1));
    crash($this, $server);
    expect(ServerAlertIncident::query()->count())->toBe(2)
        ->and(dispatchedAlerts())->toHaveCount(3);
});

test('no "back online" for an incident open more than a day', function (): void {
    $server = $this->createServerModel();
    crash($this, $server);

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(ServerAlerts::FOLLOW_UP_HOURS + 1));
    $this->states->set($server, 'running', ServerAlerts::STABLE_SECONDS + 10);
    runLater();

    expect(ServerAlertIncident::query()->sole()->resolved_at)->not->toBeNull()
        ->and(dispatchedAlerts())->toHaveCount(1);
});

test('a server alerting too often gets no more alerts for a while', function (): void {
    $server = $this->createServerModel();
    $alerts = resolve(ServerAlerts::class);

    for ($i = 0; $i < ServerAlerts::MAX_ALERTS + 1; $i++) {
        $incident = $alerts->down($server, 'crashed');
        $alerts->up($server);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(30));
    }

    expect($incident->alerted)->toBeFalse()
        ->and(ServerAlertIncident::query()->where('alerted', true)->count())->toBe(ServerAlerts::MAX_ALERTS)
        // A quiet incident gets no "back online" either.
        ->and(Queue::pushed(SendServerAlert::class)->filter(fn (SendServerAlert $job): bool => $job->incidentId === $incident->id))->toBeEmpty();

    // Once the window has passed, alerts go out again.
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(ServerAlerts::ALERT_WINDOW_HOURS));
    expect($alerts->down($server, 'crashed')?->alerted)->toBeTrue();
});

test('servers of a restarted node that stay down went offline; those that came back are not alerted', function (): void {
    $first = $this->createServerModel();
    $servers = collect([$first, ...collect(range(1, 3))->map(fn (): Server => $this->createServerModel(['node_id' => $first->node_id]))]);
    foreach ($servers as $server) {
        $this->states->set($server, 'running', 3600);
    }

    runLater(0);
    foreach ($servers->take(3) as $server) {
        $this->states->set($server, 'offline');
    }

    runLater();
    // One comes back by itself before the grace ends.
    $this->states->set($servers[0], 'running', 30);
    runLater(CrashDetector::GRACE_SECONDS + 10);

    expect(ServerCrash::query()->count())->toBe(0)
        ->and(ServerAlertIncident::query()->orderBy('server_id')->pluck('server_id')->all())->toBe([$servers[1]->id, $servers[2]->id])
        ->and(ServerAlertIncident::query()->pluck('kind')->unique()->all())->toBe(['offline']);
});

test('a stop asked for through the console is no alert', function (): void {
    $server = $this->createServerModel();
    $this->states->set($server, 'running', 3600);
    runLater(0);
    $this->states->set($server, 'offline');
    runLater();
    Activity::event('server:power.stop')->subject($server)->log();
    runLater(CrashDetector::GRACE_SECONDS + 10);

    expect(ServerAlertIncident::query()->count())->toBe(0)
        ->and(dispatchedAlerts())->toBe([]);
});

test('with the feature off nothing is opened or sent, and the crash doctor still records crashes', function (): void {
    Features::instance()->store(['crash-alerts' => false]);
    expect(CrashDetector::active())->toBeFalse();

    $server = $this->createServerModel();
    crash($this, $server);
    expect(ServerCrash::query()->count())->toBe(0);

    config()->set('monoforge.ai.enabled', true);
    config()->set('monoforge.ai.server_enabled', true);
    config()->set('monoforge.ai.crash_doctor_enabled', true);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addHour());
    crash($this, $server);

    expect(ServerCrash::query()->count())->toBe(1)
        ->and(ServerAlertIncident::query()->count())->toBe(0)
        ->and(dispatchedAlerts())->toBe([]);
});

test('an open incident is still resolved while the feature is off, without a message', function (): void {
    $server = $this->createServerModel();
    $incident = resolve(ServerAlerts::class)->down($server, 'crashed');

    Features::instance()->store(['crash-alerts' => false]);
    resolve(ServerAlerts::class)->up($server);

    expect($incident->fresh()->resolved_at)->not->toBeNull()
        ->and(dispatchedAlerts())->toHaveCount(1);
});

test('the crash check is scheduled while the crash doctor or the crash alerts are on', function (): void {
    $schedule = new Schedule;
    (new Scheduler)($schedule);
    $event = collect($schedule->events())->first(fn (Event $event): bool => str_contains((string) $event->command, (string) resolve(DetectCrashesCommand::class)->getName()));

    expect($event->filtersPass(resolve(Container::class)))->toBeTrue();

    Features::instance()->store(['crash-alerts' => false]);
    expect($event->filtersPass(resolve(Container::class)))->toBeFalse();
});
