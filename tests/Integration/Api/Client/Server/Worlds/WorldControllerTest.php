<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Client\Server\Worlds\WorldControllerTest;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Jobs\Worlds\CleanUpWorldFileJob;
use Pterodactyl\Jobs\Worlds\ExportWorldJob;
use Pterodactyl\Jobs\Worlds\ImportWorldJob;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Worlds\WorldTransferProgress;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Pterodactyl\Tests\Support\Fakes\FakeWorldWings;

uses(ClientApiIntegrationTestCase::class);

beforeEach(function (): void {
    Queue::fake();
    Sleep::fake();
});

/** A Minecraft server with a Bukkit-style world, its nether and end, and some folders that are not worlds. */
function minecraftWings(): FakeWorldWings
{
    return (new FakeWorldWings)
        ->file('server.properties', "motd=hi\nlevel-name=world\nmax-players=20\n")
        ->file('world/level.dat', 'old overworld')
        ->file('world/region/r.0.0.mca', 'old region')
        ->file('world_nether/level.dat', 'old nether')
        ->file('world_the_end/level.dat', 'old end')
        ->file('creative/level.dat', 'creative world')
        ->file('plugins/Essentials.jar', 'jar')
        ->file('logs/latest.log', 'log');
}

/** Runs a queued job of the class until it stops releasing itself (or a few times). */
function runJobs(string $class, int $times = 10): void
{
    $pushed = Queue::pushed($class);
    $job = $pushed->last();
    expect($job)->not->toBeNull();

    for ($i = 0; $i < $times; $i++) {
        app()->call([$job, 'handle']);
    }
}

/**
 * Asks for an upload URL and puts the .zip where the upload would.
 *
 * @return string the upload ID
 */
function uploadWorld(mixed $test, FakeWorldWings $wings, Server $server, mixed $user, string $zip, string $name = 'MyWorld.zip'): string
{
    $response = $test->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/worlds/upload")->assertOk();
    $id = (string) $response->json('attributes.id');
    $wings->file('.monoforge-worlds/upload-'.$id.'/'.$name, $zip);

    return $id;
}

test('the world list shows Minecraft worlds with their nether and end, current first', function (): void {
    minecraftWings();
    [$user, $server] = $this->generateTestAccount();

    $response = $this->actingAs($user)->getJson($this->link($server, '/worlds'))->assertOk()
        ->assertJsonPath('object', 'world_list')
        ->assertJsonPath('attributes.game', 'minecraft')
        ->assertJsonPath('attributes.current', 'world')
        ->assertJsonPath('attributes.transfer', null);

    expect(collect($response->json('attributes.worlds'))->map(fn (array $world): array => [$world['name'], $world['current'], $world['files']])->all())->toBe([
        ['world', true, ['world', 'world_nether', 'world_the_end']],
        ['creative', false, ['creative']],
    ])->and($response->json('attributes.max_upload_size'))->toBe($server->node->upload_size * 1024 * 1024);
});

test('worlds are only for Minecraft and Terraria servers', function (): void {
    minecraftWings();
    [$user, $server] = $this->generateTestAccount();
    $server->forceFill(['egg_id' => Egg::factory()->create(['name' => 'Nginx website', 'features' => []])->id])->save();

    $this->actingAs($user)->getJson($this->link($server, '/worlds'))
        ->assertBadRequest()
        ->assertJsonPath('errors.0.detail', 'World upload and download is only for Minecraft and Terraria servers.');
});

test('the world permissions guard each action', function (): void {
    minecraftWings();
    [$downloader, $server] = $this->generateTestAccount([Permissions::WorldDownload->value]);

    $this->actingAs($downloader)->getJson($this->link($server, '/worlds'))->assertOk();
    $this->actingAs($downloader)->postJson($this->link($server, '/worlds/upload'))->assertForbidden();
    $this->actingAs($downloader)->postJson($this->link($server, '/worlds/import'), ['upload' => str_repeat('a', 32), 'mode' => 'add', 'world' => 'x'])->assertForbidden();

    [$uploader, $other] = $this->generateTestAccount([Permissions::WorldUpload->value]);
    $this->actingAs($uploader)->getJson($this->link($other, '/worlds'))->assertOk();
    $this->actingAs($uploader)->postJson($this->link($other, '/worlds/download'), ['world' => 'world'])->assertForbidden();
    // The signed upload link is not tied to one folder, so it also needs the file manager's upload permissions.
    $this->actingAs($uploader)->postJson($this->link($other, '/worlds/upload'))->assertForbidden();

    [$builder, $fourth] = $this->generateTestAccount([Permissions::WorldUpload->value, Permissions::FileCreate->value, Permissions::FileUpdate->value]);
    $this->actingAs($builder)->postJson($this->link($fourth, '/worlds/upload'))->assertOk();

    [$console, $third] = $this->generateTestAccount([Permissions::ControlConsole->value]);
    $this->actingAs($console)->getJson($this->link($third, '/worlds'))->assertForbidden();
});

test('a download packs the world with its nether and end into a zip and signs a link to it', function (): void {
    $wings = minecraftWings();
    $wings->state = 'running';
    [$user, $server] = $this->generateTestAccount();

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => 'world'])
        ->assertAccepted()
        ->assertJsonPath('attributes.status', 'queued')
        ->json('attributes.id');

    runJobs(ExportWorldJob::class, 1);

    $transfer = $this->actingAs($user)->getJson($this->link($server, '/worlds/transfers/'.$id))->assertOk()
        ->assertJsonPath('attributes.status', 'completed')
        ->json('attributes');

    $archive = '.monoforge-worlds/'.$transfer['file_name'];
    expect($transfer['file_name'])->toMatch('/^world-\d{4}-\d{2}-\d{2}-\d{6}\.zip$/')
        ->and($wings->zipNames($archive))->toBe(['world/level.dat', 'world/region/r.0.0.mca', 'world_nether/level.dat', 'world_the_end/level.dat'])
        ->and($wings->commands)->toBe(['save-all flush'])
        ->and($transfer['download_url'])->toStartWith($server->node->getConnectionAddress().'/download/file?token=');

    $claims = json_decode(base64_decode(strtr(explode('.', explode('token=', (string) $transfer['download_url'])[1])[1], '-_', '+/')), true);
    expect($claims['file_path'])->toBe('/'.$archive)
        ->and(ActivityLog::query()->where('event', 'server:world.download')->exists())->toBeTrue();

    // The archive is deleted an hour later.
    $cleanup = Queue::pushed(CleanUpWorldFileJob::class)->last();
    expect($cleanup->path)->toBe($archive);
    app()->call([$cleanup, 'handle']);
    expect($wings->files)->not->toHaveKey($archive)
        ->and($this->actingAs($user)->getJson($this->link($server, '/worlds/transfers/'.$id))->json('attributes.download_url'))->toBeNull();
});

test('a download of a world that does not exist is refused', function (): void {
    minecraftWings();
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => '../plugins'])->assertNotFound();
    Queue::assertNothingPushed();
});

test('one world transfer runs on a server at a time', function (): void {
    minecraftWings();
    [$user, $server] = $this->generateTestAccount();

    $first = $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => 'world'])->assertAccepted()->json('attributes.id');
    $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => 'creative'])->assertStatus(409);

    $this->actingAs($user)->getJson($this->link($server, '/worlds'))->assertJsonPath('attributes.transfer.id', $first);

    runJobs(ExportWorldJob::class, 1);
    $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => 'creative'])->assertAccepted();
});

test('an upload URL points at a fresh folder and expires with it', function (): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount();

    $attributes = $this->actingAs($user)->postJson($this->link($server, '/worlds/upload'))->assertOk()->json('attributes');

    expect($attributes['id'])->toMatch('/^[a-z0-9]{32}$/')
        ->and($attributes['url'])->toContain('/upload/file?token=')
        ->and($attributes['url'])->toContain('directory=.monoforge-worlds%2Fupload-'.$attributes['id'])
        ->and($wings->directories)->toHaveKey('.monoforge-worlds/upload-'.$attributes['id'])
        ->and(Queue::pushed(CleanUpWorldFileJob::class)->last()->path)->toBe('.monoforge-worlds/upload-'.$attributes['id']);
});

test('replacing a world backs up, stops the server, swaps the world in and starts it again', function (): void {
    $wings = minecraftWings();
    $wings->state = 'running';
    $wings->stopTakes = 2;
    [$user, $server] = $this->generateTestAccount();
    $server->forceFill(['backup_limit' => 2])->save();

    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip([
        'My World/level.dat' => 'new overworld',
        'My World/region/r.1.1.mca' => 'new region',
        'My World_nether/level.dat' => 'new nether',
    ]));

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'replace', 'world' => 'world'])
        ->assertAccepted()
        ->json('attributes.id');

    $job = Queue::pushed(ImportWorldJob::class)->last();
    app()->call([$job, 'handle']);

    // The backup is running: nothing has changed yet.
    $backup = Backup::query()->where('server_id', $server->id)->firstOrFail();
    expect(WorldTransferProgress::get($server, $id)['step'])->toBe('backup')
        ->and($wings->files['world/level.dat'])->toBe('old overworld');

    app()->call([$job, 'handle']);
    $backup->forceFill(['is_successful' => true, 'completed_at' => now()])->save();
    for ($i = 0; $i < 5; $i++) {
        app()->call([$job, 'handle']);
    }

    expect(WorldTransferProgress::get($server, $id))->toMatchArray(['status' => 'completed', 'backup' => 'created'])
        ->and($wings->files['world/level.dat'])->toBe('new overworld')
        ->and($wings->files['world/region/r.1.1.mca'])->toBe('new region')
        ->and($wings->files)->not->toHaveKey('world/region/r.0.0.mca')
        ->and($wings->files['world_nether/level.dat'])->toBe('new nether')
        ->and($wings->files)->not->toHaveKey('world_the_end/level.dat')
        ->and($wings->power)->toBe(['stop', 'start'])
        ->and(collect(array_keys($wings->directories))->filter(fn (string $path): bool => str_starts_with($path, '.monoforge-worlds/upload-'))->all())->toBe([])
        ->and(ActivityLog::query()->where('event', 'server:world.replace')->exists())->toBeTrue();

    // The archive's file list was read from its end, never extracted before it was checked.
    expect($wings->downloads[0]['headers']['Range'][0])->toStartWith('bytes=-');
});

test('without a backup, replacing needs keep_old or a confirmation', function (): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount([Permissions::WorldUpload->value, Permissions::WorldDownload->value, Permissions::FileCreate->value, Permissions::FileUpdate->value]);
    $server->forceFill(['backup_limit' => 5])->save();

    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip(['level.dat' => 'new', 'region/r.0.0.mca' => 'r']));

    $this->actingAs($user)->getJson($this->link($server, '/worlds'))->assertJsonPath('attributes.can_back_up', false);
    $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'replace', 'world' => 'world'])
        ->assertStatus(422)
        ->assertJsonPath('errors.0.detail', ImportWorldJob::NO_BACKUP_MESSAGE);

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'replace', 'world' => 'world', 'keep_old' => true])
        ->assertAccepted()
        ->json('attributes.id');
    runJobs(ImportWorldJob::class, 3);

    $aside = collect(array_keys($wings->directories))->first(fn (string $path): bool => preg_match('/^world-old-[\d-]+$/', $path) === 1);
    expect(WorldTransferProgress::get($server, $id))->toMatchArray(['status' => 'completed', 'backup' => 'skipped'])
        ->and($wings->files['world/level.dat'])->toBe('new')
        ->and($aside)->not->toBeNull()
        ->and($wings->files[$aside.'/level.dat'])->toBe('old overworld')
        ->and($wings->files[$aside.'_nether/level.dat'])->toBe('old nether')
        ->and(Backup::query()->count())->toBe(0);
});

test('an upload can only be imported once, by the user who asked for it', function (): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount();
    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip(['level.dat' => 'new']));

    [$other] = $this->generateTestAccount();
    $this->actingAs($other)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Other'])->assertNotFound();

    $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Second', 'keep_old' => true])->assertAccepted();
    runJobs(ImportWorldJob::class, 3);
    $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Third'])->assertNotFound();
});

test('adding a world puts it in place and makes the server load it', function (): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount();
    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip([
        'saves/Skyblock/level.dat' => 'sky',
        'saves/Skyblock/DIM-1/region/r.0.0.mca' => 'nether region',
        '__MACOSX/saves/._Skyblock' => 'mac',
    ]));

    $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'world'])
        ->assertStatus(422);
    $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => '../escape'])
        ->assertStatus(422);

    $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Skyblock'])->assertAccepted();
    runJobs(ImportWorldJob::class, 3);

    expect($wings->files['Skyblock/level.dat'])->toBe('sky')
        ->and($wings->files['Skyblock/DIM-1/region/r.0.0.mca'])->toBe('nether region')
        ->and($wings->files['world/level.dat'])->toBe('old overworld')
        ->and($wings->files['server.properties'])->toBe("motd=hi\nlevel-name=Skyblock\nmax-players=20\n")
        ->and($wings->power)->toBe([])
        ->and(ActivityLog::query()->where('event', 'server:world.add')->exists())->toBeTrue();
});

test('a zip that would write outside its folder is refused before anything is extracted', function (): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount();
    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip([
        'world/level.dat' => 'new',
        '../plugins/Evil.jar' => 'evil',
    ]));

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Fresh'])->assertAccepted()->json('attributes.id');
    runJobs(ImportWorldJob::class, 2);

    expect(WorldTransferProgress::get($server, $id)['status'])->toBe('failed')
        ->and(WorldTransferProgress::get($server, $id)['message'])->toContain('outside the world folder')
        ->and($wings->requestsTo('*/files/decompress'))->toBe([])
        ->and($wings->files)->not->toHaveKey('plugins/Evil.jar')
        ->and($wings->files)->not->toHaveKey('Fresh/level.dat')
        ->and(ActivityLog::query()->where('event', 'server:world.failed')->exists())->toBeTrue();
});

test('a zip without a world, or with two, is refused', function (array $entries, string $message): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount();
    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip($entries));

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Fresh'])->assertAccepted()->json('attributes.id');
    runJobs(ImportWorldJob::class, 2);

    expect(WorldTransferProgress::get($server, $id)['message'])->toContain($message)
        ->and($wings->files['world/level.dat'])->toBe('old overworld');
})->with([
    'no level.dat' => [['photos/cat.png' => 'cat'], 'has no level.dat'],
    'two worlds' => [['a/level.dat' => 'a', 'b/level.dat' => 'b'], 'more than one world'],
]);

test('a file that is not a zip is refused', function (): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount();
    $upload = uploadWorld($this, $wings, $server, $user, str_repeat('not a zip ', 10));

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Fresh'])->assertAccepted()->json('attributes.id');
    runJobs(ImportWorldJob::class, 2);

    expect(WorldTransferProgress::get($server, $id)['message'])->toBe('The upload is not a .zip file.');
});

test('the file list is read from a Wings that ignores the Range header too', function (): void {
    $wings = minecraftWings();
    $wings->honourRange = false;
    [$user, $server] = $this->generateTestAccount();
    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip(['Big/level.dat' => str_repeat('x', 4096)]));

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Big'])->assertAccepted()->json('attributes.id');
    runJobs(ImportWorldJob::class, 3);

    expect(WorldTransferProgress::get($server, $id)['status'])->toBe('completed')
        ->and($wings->files['Big/level.dat'])->toBe(str_repeat('x', 4096));
});

test('a server that does not stop leaves the world as it was', function (): void {
    $wings = minecraftWings();
    $wings->state = 'running';
    $wings->stopTakes = 1000;
    [$user, $server] = $this->generateTestAccount();
    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip(['level.dat' => 'new']));

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'replace', 'world' => 'world', 'confirm_without_backup' => true])->assertAccepted()->json('attributes.id');
    $job = Queue::pushed(ImportWorldJob::class)->last();
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    $this->travel(ImportWorldJob::STOP_WAIT + 1)->seconds();
    app()->call([$job, 'handle']);

    expect(WorldTransferProgress::get($server, $id)['message'])->toContain('did not stop')
        ->and($wings->files['world/level.dat'])->toBe('old overworld');
});

test('Terraria worlds are listed from the worlds folder and an added one is picked in WORLD_NAME', function (): void {
    $wings = (new FakeWorldWings)
        ->file('saves/Worlds/Forest.wld', 'forest')
        ->file('saves/Worlds/Forest.wld.bak', 'forest backup')
        ->file('saves/Worlds/Desert.wld', 'desert');
    [$user, $server] = $this->generateTestAccount();
    $egg = Egg::factory()->create(['name' => 'Terraria Vanilla']);
    $variable = EggVariable::factory()->create(['egg_id' => $egg->id, 'env_variable' => 'WORLD_NAME', 'default_value' => 'Forest', 'user_viewable' => 1, 'user_editable' => 1, 'rules' => 'required|string|max:64']);
    $server->forceFill(['egg_id' => $egg->id])->save();

    $response = $this->actingAs($user)->getJson($this->link($server, '/worlds'))->assertOk()
        ->assertJsonPath('attributes.game', 'terraria')
        ->assertJsonPath('attributes.directory', 'saves/Worlds')
        ->assertJsonPath('attributes.current', 'Forest');
    expect(collect($response->json('attributes.worlds'))->map(fn (array $world): array => [$world['name'], $world['files']])->all())->toBe([
        ['Forest', ['Forest.wld', 'Forest.wld.bak']],
        ['Desert', ['Desert.wld']],
    ]);

    $upload = uploadWorld($this, $wings, $server, $user, FakeWorldWings::zip(['Jungle Island.wld' => 'jungle', 'Jungle Island.twld' => 'mods']));
    $this->actingAs($user)->postJson($this->link($server, '/worlds/import'), ['upload' => $upload, 'mode' => 'add', 'world' => 'Jungle'])->assertAccepted();
    runJobs(ImportWorldJob::class, 3);

    expect($wings->files['saves/Worlds/Jungle.wld'])->toBe('jungle')
        ->and($wings->files['saves/Worlds/Jungle.twld'])->toBe('mods')
        ->and(ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $variable->id)->value('variable_value'))->toBe('Jungle');

    // A download packs the .wld with the files beside it.
    $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => 'Forest'])->assertAccepted();
    runJobs(ExportWorldJob::class, 1);
    $archive = collect(array_keys($wings->files))->first(fn (string $path): bool => str_starts_with($path, '.monoforge-worlds/Forest-'));
    expect($wings->zipNames((string) $archive))->toBe(['Forest.wld', 'Forest.wld.bak']);
});

test('old items in the work folder are swept away by the next transfer', function (): void {
    $wings = minecraftWings();
    $wings->file('.monoforge-worlds/world-2026-01-01-000000.zip', 'old archive');
    $wings->modified['.monoforge-worlds/world-2026-01-01-000000.zip'] = now()->subHours(5)->toIso8601String();
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => 'world'])->assertAccepted();
    runJobs(ExportWorldJob::class, 1);

    expect($wings->files)->not->toHaveKey('.monoforge-worlds/world-2026-01-01-000000.zip');
});

test('while the feature is off the routes answer 404 and a queued transfer does not start', function (): void {
    $wings = minecraftWings();
    [$user, $server] = $this->generateTestAccount();

    $id = $this->actingAs($user)->postJson($this->link($server, '/worlds/download'), ['world' => 'world'])->assertAccepted()->json('attributes.id');
    Features::instance()->store(['world-transfer' => false]);

    $this->actingAs($user)->getJson($this->link($server, '/worlds'))
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'FeatureDisabledException');

    runJobs(ExportWorldJob::class, 1);
    expect(WorldTransferProgress::get($server, $id))->toMatchArray(['status' => 'failed', 'message' => 'World upload and download is turned off.'])
        ->and($wings->requestsTo('*/files/compress'))->toBe([])
        ->and(WorldTransferProgress::holder($server))->toBeNull();
});
