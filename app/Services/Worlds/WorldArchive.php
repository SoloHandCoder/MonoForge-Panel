<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Worlds;

use Pterodactyl\Exceptions\Worlds\WorldTransferException;

/**
 * Reads the list of entries of an uploaded world .zip from its central directory (the end of
 * the file, which is all the panel fetches) and finds the world in it, before Wings is asked
 * to extract anything:
 *
 *  - every entry name must be a plain relative path: no "..", no absolute or drive path, no
 *    NUL byte, and no symlink entry, so the extraction can only write inside its own folder;
 *  - a Minecraft world is the shallowest folder with a level.dat (with its Bukkit-style
 *    "_nether" and "_the_end" siblings); a Terraria world is the one .wld file (with its
 *    tModLoader .twld beside it). Anything else is refused with a reason the user can act on.
 *
 * Zip64 archives are read too. The central directory must fit in the tail the panel fetched.
 *
 * @phpstan-type ArchiveEntry array{name: string, directory: bool, symlink: bool}
 * @phpstan-type WorldPlan array{root: string, companions: list<string>, file: string|null}
 */
final class WorldArchive
{
    /** How much of the end of the archive the panel reads: the central directory must fit. */
    public const int TAIL_BYTES = 16 * 1024 * 1024;

    /** Most entries an uploaded world may have. */
    public const int MAX_ENTRIES = 200000;

    /** How deep in the archive the world may sit. */
    private const int MAX_DEPTH = 4;

    private const int EOCD_SIZE = 22;

    /** Folders that zip tools add and that are never the world. */
    private const array IGNORED_ROOTS = ['__MACOSX'];

    /**
     * @param  string  $tail  the last bytes of the archive (or all of it)
     * @param  int  $size  the archive's full size in bytes
     * @return list<ArchiveEntry>
     *
     * @throws WorldTransferException
     */
    public static function entries(string $tail, int $size): array
    {
        $length = mb_strlen($tail, '8bit');
        $start = $size - $length;
        throw_if($length < self::EOCD_SIZE || $start < 0, WorldTransferException::class, 'The upload is not a .zip file.');

        // The end of central directory record, searched from the end past a comment of up to 64 KiB.
        $eocd = mb_strrpos(mb_substr($tail, max(0, $length - self::EOCD_SIZE - 65535), null, '8bit'), "PK\x05\x06", 0, '8bit');
        throw_if($eocd === false, WorldTransferException::class, 'The upload is not a .zip file.');
        $eocd += max(0, $length - self::EOCD_SIZE - 65535);

        $count = self::u16($tail, $eocd + 10);
        $directorySize = self::u32($tail, $eocd + 12);
        $directoryOffset = self::u32($tail, $eocd + 16);

        if ($count === 0xFFFF || $directorySize === 0xFFFFFFFF || $directoryOffset === 0xFFFFFFFF) {
            [$count, $directorySize, $directoryOffset] = self::zip64($tail, $eocd, $start);
        }

        throw_if($count > self::MAX_ENTRIES, WorldTransferException::class, 'The .zip has more files than a world upload may have.');

        $position = $directoryOffset - $start;
        throw_if($position < 0 || $position + $directorySize > $length, WorldTransferException::class, 'The .zip has a file list the panel cannot read. Zip the world again with a standard zip tool.');

        $entries = [];
        for ($index = 0; $index < $count; $index++) {
            throw_if($position + 46 > $length || mb_substr($tail, $position, 4, '8bit') !== "PK\x01\x02", WorldTransferException::class, 'The .zip file list is damaged.');

            $madeBy = self::u16($tail, $position + 4);
            $nameLength = self::u16($tail, $position + 28);
            $extraLength = self::u16($tail, $position + 30);
            $commentLength = self::u16($tail, $position + 32);
            $attributes = self::u32($tail, $position + 38);
            $name = mb_substr($tail, $position + 46, $nameLength, '8bit');

            $entries[] = [
                'name' => self::safeName($name),
                'directory' => str_ends_with(str_replace('\\', '/', $name), '/'),
                // Made on Unix (3) with the symlink file type in the mode bits.
                'symlink' => ($madeBy >> 8) === 3 && (($attributes >> 16) & 0xF000) === 0xA000,
            ];

            $position += 46 + $nameLength + $extraLength + $commentLength;
        }

        foreach ($entries as $entry) {
            throw_if($entry['symlink'], WorldTransferException::class, "The .zip holds a link ({$entry['name']}), which a world upload may not have.");
        }

        return $entries;
    }

    /**
     * Finds the Minecraft world: the shallowest folder holding a level.dat.
     *
     * @param  list<ArchiveEntry>  $entries
     * @return WorldPlan root: the world folder in the archive ('' for the archive itself)
     *
     * @throws WorldTransferException
     */
    public static function minecraft(array $entries): array
    {
        $names = self::names($entries);
        $folders = [];
        foreach ($names as $name) {
            if (basename($name) === 'level.dat' && ! str_ends_with($name, '/')) {
                $folder = str_contains($name, '/') ? mb_substr($name, 0, (int) mb_strrpos($name, '/')) : '';
                $folders[$folder] = self::depth($folder);
            }
        }

        throw_if($folders === [], WorldTransferException::class, 'This .zip does not look like a Minecraft world: it has no level.dat. Zip the world folder (the one with level.dat in it) and try again.');

        $shallowest = min($folders);
        throw_if($shallowest > self::MAX_DEPTH, WorldTransferException::class, 'The world is too deep inside the .zip. Zip the world folder itself and try again.');

        $candidates = array_map(strval(...), array_keys(array_filter($folders, fn (int $depth): bool => $depth === $shallowest)));
        // Bukkit keeps the nether and the end beside the world, each with its own level.dat.
        $worlds = array_values(array_filter($candidates, function (string $folder) use ($candidates): bool {
            foreach (WorldLocator::COMPANION_SUFFIXES as $suffix) {
                if (str_ends_with($folder, $suffix) && in_array(mb_substr($folder, 0, -mb_strlen($suffix)), $candidates, true)) {
                    return false;
                }
            }

            return true;
        }));

        if (count($worlds) !== 1) {
            $list = implode(', ', array_slice($worlds, 0, 5));

            throw new WorldTransferException("This .zip holds more than one world ({$list}). Upload one world at a time.");
        }

        $root = $worlds[0];
        $companions = [];
        if ($root !== '') {
            foreach (WorldLocator::COMPANION_SUFFIXES as $suffix) {
                if (self::hasFolder($names, $root.$suffix)) {
                    $companions[] = $root.$suffix;
                }
            }
        }

        return ['root' => $root, 'companions' => $companions, 'file' => null];
    }

    /**
     * Finds the Terraria world: the one .wld file (and its tModLoader .twld).
     *
     * @param  list<ArchiveEntry>  $entries
     * @return WorldPlan root: the folder holding the world; file: the .wld name in it
     *
     * @throws WorldTransferException
     */
    public static function terraria(array $entries): array
    {
        $names = self::names($entries);
        $worlds = array_values(array_filter($names, fn (string $name): bool => ! str_ends_with($name, '/') && str_ends_with(mb_strtolower($name), '.wld')));

        throw_if($worlds === [], WorldTransferException::class, 'This .zip does not look like a Terraria world: it has no .wld file.');
        throw_if(count($worlds) > 1, WorldTransferException::class, 'This .zip holds more than one Terraria world. Upload one world at a time.');

        $world = $worlds[0];
        $root = str_contains($world, '/') ? mb_substr($world, 0, (int) mb_strrpos($world, '/')) : '';
        throw_if(self::depth($root) > self::MAX_DEPTH, WorldTransferException::class, 'The world is too deep inside the .zip. Zip the .wld file itself and try again.');

        $file = basename($world);
        $companions = [];
        $twld = mb_substr($world, 0, -4).'.twld';
        if (in_array($twld, $names, true)) {
            $companions[] = basename($twld);
        }

        return ['root' => $root, 'companions' => $companions, 'file' => $file];
    }

    /**
     * Normalises a name to forward slashes and refuses one that could write outside the folder
     * the archive is extracted into.
     *
     * @throws WorldTransferException
     */
    private static function safeName(string $name): string
    {
        $clean = str_replace('\\', '/', $name);
        $shown = mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', '', $clean), 0, 120);
        $unsafe = $clean === ''
            || str_contains($clean, "\0")
            || str_starts_with($clean, '/')
            || preg_match('/^[A-Za-z]:/', $clean) === 1
            || in_array('..', explode('/', $clean), true);

        throw_if($unsafe, WorldTransferException::class, "The .zip has a file that would land outside the world folder ({$shown}), so it was not used.");

        return $clean;
    }

    /**
     * Entry names, without the folders zip tools add.
     *
     * @param  list<ArchiveEntry>  $entries
     * @return list<string>
     */
    private static function names(array $entries): array
    {
        $names = [];
        foreach ($entries as $entry) {
            $first = explode('/', $entry['name'])[0];
            if (! in_array($first, self::IGNORED_ROOTS, true)) {
                $names[] = $entry['name'];
            }
        }

        return $names;
    }

    /** @param  list<string>  $names */
    private static function hasFolder(array $names, string $folder): bool
    {
        foreach ($names as $name) {
            if (str_starts_with($name, $folder.'/')) {
                return true;
            }
        }

        return false;
    }

    private static function depth(string $folder): int
    {
        return $folder === '' ? 0 : mb_substr_count($folder, '/') + 1;
    }

    /**
     * The entry count, central directory size and offset of a Zip64 archive.
     *
     * @return array{int, int, int}
     *
     * @throws WorldTransferException
     */
    private static function zip64(string $tail, int $eocd, int $start): array
    {
        $locator = $eocd - 20;
        throw_if($locator < 0 || mb_substr($tail, $locator, 4, '8bit') !== "PK\x06\x07", WorldTransferException::class, 'The .zip has a file list the panel cannot read. Zip the world again with a standard zip tool.');

        $record = self::u64($tail, $locator + 8) - $start;
        throw_if($record < 0 || $record + 56 > mb_strlen($tail, '8bit') || mb_substr($tail, $record, 4, '8bit') !== "PK\x06\x06", WorldTransferException::class, 'The .zip has a file list the panel cannot read. Zip the world again with a standard zip tool.');

        return [self::u64($tail, $record + 32), self::u64($tail, $record + 40), self::u64($tail, $record + 48)];
    }

    private static function u16(string $data, int $offset): int
    {
        $value = unpack('v', mb_substr($data, $offset, 2, '8bit'));

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    private static function u32(string $data, int $offset): int
    {
        $value = unpack('V', mb_substr($data, $offset, 4, '8bit'));

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    private static function u64(string $data, int $offset): int
    {
        $value = unpack('P', mb_substr($data, $offset, 8, '8bit'));

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }
}
