<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Client\Server\Minecraft\MinecraftPlayerControllerTest;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Data\ServerState;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Games\Minecraft\MojangProfiles;
use Pterodactyl\Services\Query\QueryStatus;
use Pterodactyl\Services\Query\ServerQuery;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Pterodactyl\Tests\Support\Fakes\FakePluginWorld;

uses(ClientApiIntegrationTestCase::class);

const NOTCH_UUID = '069a79f4-44e9-4726-a5be-fca90e38aaf5';
const JEB_UUID = '853c80ef-3c37-49fd-aa49-938b674adae6';

/** The power state Wings reports, which a test can change. */
final class FakeServerState implements ReadsServerState
{
    public int $reads = 0;

    public function __construct(public string $state = 'offline') {}

    public function read(Server $server): ServerState
    {
        $this->reads++;

        return new ServerState($this->state, false, 0, 0, 0, 0, 0, 0);
    }
}

/** The console, which records what was sent. */
final class FakeConsole implements SendsServerCommands
{
    /** @var list<string> */
    public array $sent = [];

    public function send(Server $server, string $command): void
    {
        $this->sent[] = $command;
    }
}

/**
 * A server's files behind fake Wings, Mojang's lookup API (Notch, jeb_ and Griefer exist) and a
 * fake power state and console.
 *
 * @return array{FakePluginWorld, FakeServerState, FakeConsole}
 */
function playersWorld(string $state = 'offline', bool $mojangUp = true): array
{
    $world = (new FakePluginWorld)->file('server.properties', "online-mode=true\nwhite-list=true\nop-permission-level=3\n");
    $accounts = ['notch' => ['069a79f444e94726a5befca90e38aaf5', 'Notch'], 'jeb_' => ['853c80ef3c3749fdaa49938b674adae6', 'jeb_'], 'griefer' => ['0123456789abcdef0123456789abcdef', 'Griefer']];
    $world->catalog[MojangProfiles::LOOKUP_URL.'*'] = function (Request $request) use ($accounts, $mojangUp): PromiseInterface {
        if (! $mojangUp) {
            return Http::response('', 503);
        }

        $name = mb_strtolower(rawurldecode(basename((string) parse_url($request->url(), PHP_URL_PATH))));

        return isset($accounts[$name]) ? Http::response(['id' => $accounts[$name][0], 'name' => $accounts[$name][1]]) : Http::response('', 204);
    };

    $states = new FakeServerState($state);
    $console = new FakeConsole;
    app()->instance(ReadsServerState::class, $states);
    app()->instance(SendsServerCommands::class, $console);

    return [$world, $states, $console];
}

/** @return list<array<string, mixed>> */
function listFile(FakePluginWorld $world, string $file): array
{
    return json_decode($world->files[$file] ?? '[]', true, 16, JSON_THROW_ON_ERROR);
}

test('the players page is only for Minecraft servers', function (): void {
    playersWorld();
    [$user, $server] = $this->generateTestAccount();
    $egg = Egg::factory()->create(['name' => 'Nginx website', 'features' => []]);
    $server->forceFill(['egg_id' => $egg->id])->save();

    $this->actingAs($user)->getJson($this->link($server, '/minecraft/players'))
        ->assertBadRequest()
        ->assertJsonPath('errors.0.detail', 'This server does not run Minecraft Java.');
});

test('reading needs players.read, changing needs players.manage, and only managers see IP bans', function (): void {
    [$world] = playersWorld();
    $world->file('banned-ips.json', json_encode([['ip' => '203.0.113.7', 'created' => '2026-12-01 10:00:00 +0000', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'Spam']]));

    [$reader, $server] = $this->generateTestAccount([Permissions::PlayersRead->value]);
    $this->actingAs($reader)->getJson($this->link($server, '/minecraft/players'))->assertOk()->assertJsonPath('attributes.ip_bans', null);
    $this->actingAs($reader)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'Notch'])->assertForbidden();
    $this->actingAs($reader)->deleteJson($this->link($server, '/minecraft/players/bans/Notch'))->assertForbidden();
    $this->actingAs($reader)->postJson($this->link($server, '/minecraft/players/kick'), ['name' => 'Notch'])->assertForbidden();

    [$console, $other] = $this->generateTestAccount([Permissions::ControlConsole->value]);
    $this->actingAs($console)->getJson($this->link($other, '/minecraft/players'))->assertForbidden();

    [$manager, $third] = $this->generateTestAccount([Permissions::PlayersRead->value, Permissions::PlayersManage->value]);
    $this->actingAs($manager)->getJson($this->link($third, '/minecraft/players'))->assertOk()->assertJsonPath('attributes.ip_bans.0.ip', '203.0.113.7');
});

test('the overview reads the list files, sorted by name, and who is online while the server runs', function (): void {
    [$world] = playersWorld('running');
    $world->file('whitelist.json', json_encode([['uuid' => JEB_UUID, 'name' => 'jeb_'], ['uuid' => NOTCH_UUID, 'name' => 'Notch'], ['uuid' => 'x', 'name' => 'alex'], ['broken' => true]]))
        ->file('ops.json', json_encode([['uuid' => NOTCH_UUID, 'name' => 'Notch', 'level' => 4, 'bypassesPlayerLimit' => true]]))
        ->file('banned-players.json', '{not json');

    $query = Mockery::mock(ServerQuery::class);
    $query->shouldReceive('status')->andReturn(new QueryStatus(2, 20, 'hi', '1.21.4', ['Notch', 'alex']));
    $this->app->instance(ServerQuery::class, $query);

    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->getJson($this->link($server, '/minecraft/players'))
        ->assertOk()
        ->assertJsonPath('object', 'minecraft_players')
        ->assertJsonPath('attributes.running', true)
        ->assertJsonPath('attributes.online_mode', true)
        ->assertJsonPath('attributes.whitelist_enabled', true)
        ->assertJsonPath('attributes.online', ['available' => true, 'count' => 2, 'max' => 20, 'players' => ['alex', 'Notch']])
        ->assertJsonPath('attributes.whitelist.*.name', ['alex', 'jeb_', 'Notch'])
        ->assertJsonPath('attributes.ops.0', ['uuid' => NOTCH_UUID, 'name' => 'Notch', 'level' => 4, 'bypasses_player_limit' => true])
        ->assertJsonPath('attributes.bans', [])
        ->assertJsonPath('attributes.ip_bans', [])
        ->assertJsonPath('attributes.problems', ['banned-players.json is not a valid list. Fix or delete it in Files first.']);
});

test('a stopped server gets its list file edited, with the UUID from Mojang', function (): void {
    [$world, , $console] = playersWorld();
    $world->file('whitelist.json', json_encode([['uuid' => JEB_UUID, 'name' => 'jeb_', 'extra' => 'kept']]));
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'notch'])
        ->assertOk()
        ->assertJsonPath('attributes', ['list' => 'whitelist', 'method' => 'file', 'name' => 'Notch', 'uuid' => NOTCH_UUID]);

    expect(listFile($world, 'whitelist.json'))->toBe([
        ['uuid' => JEB_UUID, 'name' => 'jeb_', 'extra' => 'kept'],
        ['uuid' => NOTCH_UUID, 'name' => 'Notch'],
    ])->and($console->sent)->toBe([]);

    $log = ActivityLog::query()->where('event', 'server:players.whitelist-add')->sole();
    expect($log->properties->all())->toBe(['name' => 'Notch']);

    // The lookup is cached: adding Notch as an operator does not ask Mojang again.
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/ops'), ['name' => 'Notch'])->assertOk();
    expect($world->requestsTo(MojangProfiles::LOOKUP_URL.'*'))->toHaveCount(1)
        ->and(listFile($world, 'ops.json'))->toBe([['uuid' => NOTCH_UUID, 'name' => 'Notch', 'level' => 3, 'bypassesPlayerLimit' => false]]);
});

test('bans and IP bans written to the file carry a reason, a date and "forever"', function (): void {
    [$world] = playersWorld();
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/bans'), ['name' => 'Griefer', 'reason' => 'Griefing spawn'])->assertOk();
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/ip-bans'), ['ip' => '2001:db8::7'])
        ->assertOk()
        ->assertJsonPath('attributes', ['list' => 'ip-bans', 'method' => 'file', 'name' => null, 'uuid' => null]);

    $ban = listFile($world, 'banned-players.json')[0];
    $ipBan = listFile($world, 'banned-ips.json')[0];
    expect($ban)->toMatchArray(['uuid' => '01234567-89ab-cdef-0123-456789abcdef', 'name' => 'Griefer', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'Griefing spawn'])
        ->and($ban['created'])->toMatch('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \+0000$/')
        ->and($ipBan)->toMatchArray(['ip' => '2001:db8::7', 'reason' => 'Banned by an operator.'])
        ->and(ActivityLog::query()->where('event', 'server:players.ban-ip')->sole()->properties->all())->toBe([]);
});

test('an offline-mode server does not ask Mojang and uses the offline UUID', function (): void {
    [$world] = playersWorld();
    $world->file('server.properties', "online-mode=false\n");
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'Nobody_Here'])
        ->assertOk()
        ->assertJsonPath('attributes.uuid', MojangProfiles::offlineUuid('Nobody_Here'));

    expect($world->requestsTo(MojangProfiles::LOOKUP_URL.'*'))->toBe([])
        ->and(MojangProfiles::offlineUuid('Notch'))->toBe('b50ad385-829d-3141-a216-7e7d7539ba7f');
});

test('a name nobody has, a player already listed and one not listed are refused', function (): void {
    [$world] = playersWorld();
    $world->file('whitelist.json', json_encode([['uuid' => NOTCH_UUID, 'name' => 'Notch']]));
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'NoSuchPlayer'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'No Minecraft account is called NoSuchPlayer.');
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'NOTCH'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'NOTCH is already on the whitelist.');
    $this->actingAs($user)->deleteJson($this->link($server, '/minecraft/players/ops/Notch'))
        ->assertNotFound()
        ->assertJsonPath('errors.0.detail', 'Notch is not an operator.');
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/friends'), ['name' => 'Notch'])->assertNotFound();
});

test('removing from a stopped server edits the file and keeps the other entries', function (): void {
    [$world] = playersWorld();
    $world->file('banned-players.json', json_encode([
        ['uuid' => NOTCH_UUID, 'name' => 'Notch', 'created' => 'x', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'a'],
        ['uuid' => JEB_UUID, 'name' => 'jeb_', 'created' => 'x', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'b'],
    ]));
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->deleteJson($this->link($server, '/minecraft/players/bans/notch'))
        ->assertOk()
        ->assertJsonPath('attributes', ['list' => 'bans', 'method' => 'file', 'name' => 'Notch', 'uuid' => NOTCH_UUID]);

    expect(array_column(listFile($world, 'banned-players.json'), 'name'))->toBe(['jeb_'])
        ->and(ActivityLog::query()->where('event', 'server:players.pardon')->sole()->properties->all())->toBe(['name' => 'Notch'])
        ->and($world->requestsTo(MojangProfiles::LOOKUP_URL.'*'))->toBe([]);
});

test('a running server gets the console command instead of a file edit', function (): void {
    [$world, , $console] = playersWorld('running');
    $world->file('ops.json', json_encode([['uuid' => JEB_UUID, 'name' => 'jeb_', 'level' => 4]]))
        ->file('banned-ips.json', json_encode([['ip' => '203.0.113.7']]));
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'notch'])
        ->assertOk()
        ->assertJsonPath('attributes.method', 'command');
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/bans'), ['name' => 'Griefer', 'reason' => 'Griefing spawn'])->assertOk();
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/ip-bans'), ['ip' => '198.51.100.4', 'reason' => 'Bots'])->assertOk();
    $this->actingAs($user)->deleteJson($this->link($server, '/minecraft/players/ops/JEB_'))->assertOk();
    $this->actingAs($user)->deleteJson($this->link($server, '/minecraft/players/ip-bans/203.0.113.7'))->assertOk();
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/kick'), ['name' => 'Notch', 'reason' => 'Be right back'])->assertNoContent();

    expect($console->sent)->toBe([
        'whitelist add Notch',
        'ban Griefer Griefing spawn',
        'ban-ip 198.51.100.4 Bots',
        'deop jeb_',
        'pardon-ip 203.0.113.7',
        'kick Notch Be right back',
    ])->and($world->files)->not->toHaveKey('whitelist.json')
        ->and($world->requestsTo('*/files/write*'))->toBe([])
        ->and(ActivityLog::query()->where('event', 'server:players.kick')->sole()->properties->all())->toBe(['name' => 'Notch']);
});

test('a name from the list file only reaches the console when it is a plain Minecraft name', function (): void {
    [$world, , $console] = playersWorld('running');
    // "Kat" spelled with the Kelvin sign, which lowercases to a plain k.
    $world->file('whitelist.json', json_encode([['uuid' => NOTCH_UUID, 'name' => "\u{212A}at"]]));
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->deleteJson($this->link($server, '/minecraft/players/whitelist/kat'))->assertOk();

    expect($console->sent)->toBe(['whitelist remove kat']);
});

test('while Mojang is down a running server still gets the command, a stopped one is refused', function (): void {
    [$world, $states, $console] = playersWorld('running', mojangUp: false);
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'Notch'])->assertOk();
    expect($console->sent)->toBe(['whitelist add Notch']);

    $states->state = 'offline';
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/ops'), ['name' => 'Notch'])
        ->assertStatus(502)
        ->assertJsonPath('errors.0.detail', 'Mojang did not answer. Try again in a minute.');
    expect($world->files)->not->toHaveKey('ops.json');
});

test('a server that is starting or stopping is left alone, and kicks need it running', function (): void {
    [, $states, $console] = playersWorld('starting');
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'Notch'])
        ->assertConflict()
        ->assertJsonPath('errors.0.detail', 'The server is starting or stopping. Try again once it is running or stopped.');

    $states->state = 'offline';
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/kick'), ['name' => 'Notch'])->assertConflict();

    expect($console->sent)->toBe([]);
});

test('names, addresses and reasons that could reach the console are checked', function (array $body, string $list): void {
    [, , $console] = playersWorld('running');
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/'.$list), $body)->assertUnprocessable();

    expect($console->sent)->toBe([]);
})->with([
    'a space in the name' => [['name' => 'Notch op Griefer'], 'whitelist'],
    'a long name' => [['name' => str_repeat('a', 17)], 'ops'],
    'a line break in the reason' => [['name' => 'Notch', 'reason' => "x\nop Griefer"], 'bans'],
    'a kick reason with a line break' => [['name' => 'Notch', 'reason' => "x\rstop"], 'kick'],
    'not an address' => [['ip' => '203.0.113.7; stop'], 'ip-bans'],
]);

test('removing checks the name or address in the address', function (): void {
    playersWorld('running');
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->deleteJson($this->link($server, '/minecraft/players/ip-bans/not-an-ip'))
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'That is not an IP address.');
    $this->actingAs($user)->deleteJson($this->link($server, '/minecraft/players/whitelist/'.rawurlencode('a b')))->assertUnprocessable();
});

test('a list file that is not valid JSON is never overwritten', function (): void {
    [$world] = playersWorld();
    $world->file('whitelist.json', '{"oops"');
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'Notch'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'whitelist.json is not a valid list. Fix or delete it in Files first.');

    expect($world->files['whitelist.json'])->toBe('{"oops"');
});

test('the players routes answer 404 while the feature is off', function (): void {
    playersWorld();
    [$user, $server] = $this->generateTestAccount();

    Features::instance()->store(['minecraft-players' => false]);

    $this->actingAs($user)->getJson($this->link($server, '/minecraft/players'))
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    $this->actingAs($user)->postJson($this->link($server, '/minecraft/players/whitelist'), ['name' => 'Notch'])->assertNotFound();
});
