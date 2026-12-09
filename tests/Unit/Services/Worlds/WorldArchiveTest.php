<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Unit\Services\Worlds\WorldArchiveTest;

use Pterodactyl\Exceptions\Worlds\WorldTransferException;
use Pterodactyl\Services\Worlds\WorldArchive;
use ZipArchive;

/**
 * @param  array<string, string>  $entries
 * @param  list<string>  $links  entry names stored as Unix symlinks
 */
function archive(array $entries, array $links = [], string $prefix = ''): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'world');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $contents) {
        $zip->addFromString($name, $contents);
        if (in_array($name, $links, true)) {
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
    }

    $zip->close();
    $data = $prefix.file_get_contents($path);
    @unlink($path);

    return $data;
}

/** @return list<string> */
function names(string $zip): array
{
    return array_column(WorldArchive::entries($zip, mb_strlen($zip, '8bit')), 'name');
}

test('the entries are read from the central directory, also from just the tail', function (): void {
    $zip = archive(['world/level.dat' => str_repeat('a', 5000), 'world/region/r.0.0.mca' => random_bytes(20000)]);

    expect(names($zip))->toBe(['world/level.dat', 'world/region/r.0.0.mca']);

    $tail = mb_substr($zip, -300, null, '8bit');
    expect(array_column(WorldArchive::entries($tail, mb_strlen($zip, '8bit')), 'name'))->toBe(['world/level.dat', 'world/region/r.0.0.mca']);
});

test('names that leave the folder are refused', function (string $name): void {
    expect(fn (): array => names(archive(['world/level.dat' => 'x', $name => 'evil'])))
        ->toThrow(WorldTransferException::class, 'outside the world folder');
})->with(['../server.jar', 'world/../../plugins/evil.jar', 'C:/Windows/evil.dll', '..\\evil.jar']);

test('a symlink entry is refused', function (): void {
    expect(fn (): array => names(archive(['world/level.dat' => 'x', 'world/link' => '/etc/passwd'], ['world/link'])))
        ->toThrow(WorldTransferException::class, 'holds a link');
});

test('a central directory that does not fit in the tail, or no zip at all, is refused', function (): void {
    $zip = archive(['level.dat' => 'x', 'region/r.0.0.mca' => random_bytes(1000)]);

    expect(fn (): array => WorldArchive::entries(mb_substr($zip, -30, null, '8bit'), mb_strlen($zip, '8bit')))->toThrow(WorldTransferException::class)
        ->and(fn (): array => WorldArchive::entries(str_repeat('x', 100), 100))->toThrow(WorldTransferException::class, 'not a .zip');
});

test('the Minecraft world is the shallowest folder with a level.dat, with its nether and end', function (): void {
    $plan = WorldArchive::minecraft(WorldArchive::entries($zip = archive([
        'Server/world/level.dat' => 'x',
        'Server/world/DIM1/level.dat' => 'x',
        'Server/world_nether/level.dat' => 'x',
        'Server/world_the_end/level.dat' => 'x',
        '__MACOSX/Server/world/._level.dat' => 'x',
    ]), mb_strlen($zip, '8bit')));

    expect($plan)->toBe(['root' => 'Server/world', 'companions' => ['Server/world_nether', 'Server/world_the_end'], 'file' => null]);

    $top = WorldArchive::minecraft(WorldArchive::entries($zip = archive(['level.dat' => 'x', 'region/r.0.0.mca' => 'x']), mb_strlen($zip, '8bit')));
    expect($top)->toBe(['root' => '', 'companions' => [], 'file' => null]);
});

test('the Terraria world is the one .wld file with its .twld', function (): void {
    $plan = WorldArchive::terraria(WorldArchive::entries($zip = archive(['Worlds/Big Map.wld' => 'x', 'Worlds/Big Map.twld' => 'y', 'Worlds/Big Map.wld.bak' => 'z']), mb_strlen($zip, '8bit')));

    expect($plan)->toBe(['root' => 'Worlds', 'companions' => ['Big Map.twld'], 'file' => 'Big Map.wld'])
        ->and(fn (): array => WorldArchive::terraria(WorldArchive::entries($zip = archive(['a.wld' => 'x', 'b.wld' => 'y']), mb_strlen($zip, '8bit'))))
        ->toThrow(WorldTransferException::class, 'more than one');
});
