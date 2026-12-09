<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Services\UsageHistory\UsageHistoryTest;

use Carbon\CarbonImmutable;
use Illuminate\Database\Console\PruneCommand;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Pterodactyl\Contracts\Servers\ReadsServerStates;
use Pterodactyl\Data\ServerState;
use Pterodactyl\Data\ServerStateUnavailable;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerUsageSample;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Query\QueryStatus;
use Pterodactyl\Services\Query\ServerQuery;
use Pterodactyl\Services\UsageHistory\UsageCompactor;
use Pterodactyl\Services\UsageHistory\UsageHistory;
use Pterodactyl\Services\UsageHistory\UsageSampler;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use RuntimeException;

uses(IntegrationTestCase::class);
uses(DatabaseTransactions::class);

/** The Wings readings the sampler gets, by server uuid; counts the servers it was asked for. */
final class FakeStates implements ReadsServerStates
{
    /** @var array<string, ServerState|ServerStateUnavailable> */
    public array $states = [];

    public int $asked = 0;

    public function read(iterable $servers): array
    {
        $result = [];
        foreach ($servers as $server) {
            $this->asked++;
            if (isset($this->states[$server->uuid])) {
                $result[$server->uuid] = $this->states[$server->uuid];
            }
        }

        return $result;
    }

    public function set(Server $server, string $state, float $cpu = 0, int $memory = 0, int $disk = 0, int $rx = 0, int $tx = 0, int $uptimeSeconds = 3600): void
    {
        $this->states[$server->uuid] = ServerState::fromDaemon([
            'state' => $state,
            'utilization' => [
                'cpu_absolute' => $cpu,
                'memory_bytes' => $memory,
                'disk_bytes' => $disk,
                'network' => ['rx_bytes' => $rx, 'tx_bytes' => $tx],
                'uptime' => $uptimeSeconds * 1000,
            ],
        ]);
    }
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-09 12:00:30');

    $this->states = new FakeStates;
    $this->app->instance(ReadsServerStates::class, $this->states);

    $this->query = Mockery::mock(ServerQuery::class);
    $this->query->allows('isUnresponsive')->andReturnFalse();
    $this->query->allows('status')->andReturnNull()->byDefault();
    $this->app->instance(ServerQuery::class, $this->query);
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** Runs the sampler after $seconds more seconds. */
function sampleLater(int $seconds = 60): int
{
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));

    return resolve(UsageSampler::class)->run();
}

/** A stored row. */
function usageRow(Server $server, int $resolution, string $at, array $values = []): ServerUsageSample
{
    return ServerUsageSample::query()->create([
        'server_id' => $server->id,
        'resolution' => $resolution,
        'taken_at' => CarbonImmutable::parse($at),
        'samples' => 1,
        'cpu' => 1000,
        'memory_bytes' => 1000,
        'disk_bytes' => 5000,
        'rx_bytes' => 600,
        'tx_bytes' => 60,
        'players' => null,
        ...$values,
    ]);
}

test('running servers get one compact row a minute; stopped and unreadable ones get none', function (): void {
    $running = $this->createServerModel();
    $stopped = $this->createServerModel(['node_id' => $running->node_id]);
    $unreadable = $this->createServerModel(['node_id' => $running->node_id]);
    $suspended = $this->createServerModel(['node_id' => $running->node_id, 'status' => Server::STATUS_SUSPENDED]);

    $this->states->set($running, 'running', cpu: 37.456, memory: 1_500_000_000, disk: 3_000_000_000, rx: 10_000, tx: 2_000);
    $this->states->set($stopped, 'offline', disk: 1_000);
    $this->states->states[$unreadable->uuid] = ServerStateUnavailable::fromDaemon(new DaemonConnectionException(new RuntimeException('down')));

    expect(sampleLater(0))->toBe(1);

    $row = ServerUsageSample::query()->sole();
    expect($row->server_id)->toBe($running->id)
        ->and($row->resolution)->toBe(60)
        ->and($row->taken_at->toDateTimeString())->toBe('2026-12-09 12:00:00')
        ->and($row->samples)->toBe(1)
        ->and($row->cpu)->toBe(3746)
        ->and($row->memory_bytes)->toBe(1_500_000_000)
        ->and($row->disk_bytes)->toBe(3_000_000_000)
        // No earlier counters to compare with yet.
        ->and($row->rx_bytes)->toBe(0)
        ->and($row->tx_bytes)->toBe(0)
        ->and($row->players)->toBeNull()
        // The suspended server is never read.
        ->and($this->states->asked)->toBe(3);

    // A second run within the same minute keeps the first row.
    expect(sampleLater(10))->toBe(0)
        ->and(ServerUsageSample::query()->count())->toBe(1);
});

test('traffic is the bytes of the last minute, and starts again after a restart', function (): void {
    $server = $this->createServerModel();

    $this->states->set($server, 'running', rx: 10_000, tx: 2_000);
    sampleLater(0);
    $this->states->set($server, 'running', rx: 16_000, tx: 2_600);
    sampleLater();
    // Restarted 20 seconds ago: the counters started again at zero.
    $this->states->set($server, 'running', rx: 900, tx: 300, uptimeSeconds: 20);
    sampleLater();
    // A late run (three minutes) spreads its bytes over the minutes it covers.
    $this->states->set($server, 'running', rx: 3_900, tx: 600, uptimeSeconds: 200);
    sampleLater(180);

    $rows = ServerUsageSample::query()->oldest('taken_at')->get();
    expect($rows->pluck('rx_bytes')->all())->toBe([0, 6_000, 900, 1_000])
        ->and($rows->pluck('tx_bytes')->all())->toBe([0, 600, 300, 100]);
});

test('players come from the shared game query', function (): void {
    $server = $this->createServerModel();
    $this->states->set($server, 'running');
    $this->query->allows('status')->andReturn(new QueryStatus(7, 20, null, null, []));

    sampleLater(0);

    expect(ServerUsageSample::query()->sole()->players)->toBe(7);
});

test('a game that does not answer leaves players unknown without failing the run', function (): void {
    $server = $this->createServerModel();
    $this->states->set($server, 'running');
    $this->query->allows('status')->andThrow(new RuntimeException('timeout'));

    expect(sampleLater(0))->toBe(1)
        ->and(ServerUsageSample::query()->sole()->players)->toBeNull();
});

test('nothing is sampled while the feature is off', function (): void {
    $server = $this->createServerModel();
    $this->states->set($server, 'running');
    Features::instance()->store(['usage-history' => false]);

    expect(sampleLater(0))->toBe(0)
        ->and($this->states->asked)->toBe(0)
        ->and(ServerUsageSample::query()->count())->toBe(0);

    Artisan::call('p:server:sample-usage');
    expect(ServerUsageSample::query()->count())->toBe(0);
});

test('compaction merges minute rows after a day and 5-minute rows after a week, weighing averages', function (): void {
    CarbonImmutable::setTestNow('2026-12-09 12:02:00');
    $server = $this->createServerModel();

    // Older than a day, all in the 5-minute bucket of 10:00 the day before.
    usageRow($server, 60, '2026-12-08 10:00:00', ['cpu' => 1000, 'memory_bytes' => 100, 'disk_bytes' => 10, 'rx_bytes' => 60, 'players' => 2]);
    usageRow($server, 60, '2026-12-08 10:01:00', ['cpu' => 3000, 'memory_bytes' => 300, 'disk_bytes' => 20, 'rx_bytes' => 120, 'players' => 5]);
    usageRow($server, 60, '2026-12-08 10:04:00', ['cpu' => 2000, 'memory_bytes' => 200, 'disk_bytes' => 30, 'rx_bytes' => 180, 'players' => null]);
    // In the bucket that is not over a day old yet (12:00 to 12:05 the day before): kept.
    usageRow($server, 60, '2026-12-08 12:01:00');
    // A week old, in the hourly bucket of 09:00 eight days ago.
    usageRow($server, 300, '2026-12-01 09:05:00', ['samples' => 5, 'cpu' => 1000]);
    usageRow($server, 300, '2026-12-01 09:10:00', ['samples' => 1, 'cpu' => 7000]);

    expect(resolve(UsageCompactor::class)->run())->toBe(5);

    $rows = ServerUsageSample::query()->oldest('taken_at')->get();
    expect($rows->map(fn (ServerUsageSample $row): string => $row->resolution.'@'.$row->taken_at->toDateTimeString())->all())->toBe([
        '3600@2026-12-01 09:00:00',
        '300@2026-12-08 10:00:00',
        '60@2026-12-08 12:01:00',
    ]);

    [$hour, $five] = [$rows[0], $rows[1]];
    expect($five->samples)->toBe(3)
        ->and($five->cpu)->toBe(2000)
        ->and($five->memory_bytes)->toBe(200)
        ->and($five->disk_bytes)->toBe(30)
        ->and($five->rx_bytes)->toBe(360)
        ->and($five->players)->toBe(5)
        ->and($hour->samples)->toBe(6)
        ->and($hour->cpu)->toBe(2000);

    // Running it again changes nothing.
    expect(resolve(UsageCompactor::class)->run())->toBe(0)
        ->and(ServerUsageSample::query()->count())->toBe(3);
});

test('rows older than 30 days are pruned, and go with their server', function (): void {
    $server = $this->createServerModel();
    $old = usageRow($server, 3600, '2026-11-08 09:00:00');
    $kept = usageRow($server, 3600, '2026-11-10 09:00:00');

    Artisan::call(PruneCommand::class, ['--model' => [ServerUsageSample::class]]);

    expect(ServerUsageSample::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(ServerUsageSample::query()->find($old->id))->toBeNull();

    $server->delete();
    expect(ServerUsageSample::query()->count())->toBe(0);
});

test('the history merges rows into even points and leaves stopped stretches out', function (): void {
    CarbonImmutable::setTestNow('2026-12-09 12:02:31');
    $server = $this->createServerModel();

    usageRow($server, 60, '2026-12-09 11:50:00', ['cpu' => 1000, 'rx_bytes' => 6_000, 'tx_bytes' => 600, 'players' => 1]);
    usageRow($server, 60, '2026-12-09 11:51:00', ['cpu' => 2000, 'rx_bytes' => 12_000, 'tx_bytes' => 600, 'players' => 3]);
    usageRow($server, 60, '2026-12-09 12:01:00', ['cpu' => 4567, 'disk_bytes' => 9_000]);
    // Merged rows count with their weight.
    usageRow($server, 300, '2026-12-08 13:00:00', ['samples' => 5, 'rx_bytes' => 3_000]);
    // Outside the day.
    usageRow($server, 300, '2026-12-08 11:00:00');

    $history = resolve(UsageHistory::class)->read($server, '24h');

    expect($history['range'])->toBe('24h')
        ->and($history['bucket_seconds'])->toBe(300)
        ->and($history['from'])->toBe('2026-12-08T12:00:00+00:00')
        ->and($history['to'])->toBe('2026-12-09T12:02:31+00:00')
        ->and($history['points'])->toBe([
            ['at' => '2026-12-08T13:00:00+00:00', 'cpu' => 10.0, 'memory_bytes' => 1000, 'disk_bytes' => 5000, 'network_rx_bytes_per_second' => 10, 'network_tx_bytes_per_second' => 0, 'players' => null],
            ['at' => '2026-12-09T11:50:00+00:00', 'cpu' => 15.0, 'memory_bytes' => 1000, 'disk_bytes' => 5000, 'network_rx_bytes_per_second' => 150, 'network_tx_bytes_per_second' => 10, 'players' => 3],
            ['at' => '2026-12-09T12:00:00+00:00', 'cpu' => 45.7, 'memory_bytes' => 1000, 'disk_bytes' => 9000, 'network_rx_bytes_per_second' => 10, 'network_tx_bytes_per_second' => 1, 'players' => null],
        ]);

    // Cached for a minute.
    usageRow($server, 60, '2026-12-09 11:40:00');
    expect(resolve(UsageHistory::class)->read($server, '24h')['points'])->toHaveCount(3);
    Cache::forget(UsageHistory::cacheKey($server, '24h'));
    expect(resolve(UsageHistory::class)->read($server, '24h')['points'])->toHaveCount(4);

    // A week in hourly points.
    $week = resolve(UsageHistory::class)->read($server, '7d');
    expect($week['bucket_seconds'])->toBe(3600)
        ->and(array_column($week['points'], 'at'))->toBe([
            '2026-12-08T11:00:00+00:00',
            '2026-12-08T13:00:00+00:00',
            '2026-12-09T11:00:00+00:00',
            '2026-12-09T12:00:00+00:00',
        ]);
});
