<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Worlds;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

/**
 * Where a queued world download or upload is, kept in the cache for a day so the Worlds page
 * can poll it by its ID, plus the server's transfer slot: one world transfer runs on a server
 * at a time.
 *
 * Each transfer keeps the details its job needs between runs under `internal`; they are never
 * sent to the browser (see visible()).
 *
 * @phpstan-type TransferProgress array{id: string, type: string, status: string, step: string|null, message: string|null, world: string, file_name: string|null, backup: string|null, internal: array<string, mixed>}
 * @phpstan-type VisibleProgress array{id: string, type: string, status: string, step: string|null, message: string|null, world: string, file_name: string|null, backup: string|null}
 */
final class WorldTransferProgress
{
    public const string DOWNLOAD = 'download';

    public const string UPLOAD = 'upload';

    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string COMPLETED = 'completed';

    public const string FAILED = 'failed';

    private const int KEEP_SECONDS = 86400;

    /** The slot outlives the longest transfer (a backup wait plus a large archive). */
    private const int SLOT_SECONDS = 7200;

    /**
     * @param  array<string, mixed>  $internal
     * @return TransferProgress
     */
    public static function start(Server $server, string $type, string $world, array $internal = []): array
    {
        $progress = [
            'id' => (string) Str::uuid(),
            'type' => $type,
            'status' => self::QUEUED,
            'step' => null,
            'message' => null,
            'world' => $world,
            'file_name' => null,
            'backup' => null,
            'internal' => $internal,
        ];
        Cache::put(self::key($server, $progress['id']), $progress, self::KEEP_SECONDS);

        return $progress;
    }

    /** @return TransferProgress|null */
    public static function get(Server $server, string $id): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $value = Cache::get(self::key($server, $id));

        /** @var TransferProgress|null $value */
        return is_array($value) ? $value : null;
    }

    /**
     * @param  array{status?: string, step?: string|null, message?: string|null, file_name?: string|null, backup?: string|null}  $changes
     * @param  array<string, mixed>  $internal  merged into the job's own details
     */
    public static function update(Server $server, string $id, array $changes, array $internal = []): void
    {
        $current = self::get($server, $id);
        if ($current !== null) {
            $current = [...$current, ...$changes];
            $current['internal'] = [...$current['internal'], ...$internal];
            Cache::put(self::key($server, $id), $current, self::KEEP_SECONDS);
        }
    }

    /**
     * What the page sees: everything but the job's own details.
     *
     * @param  TransferProgress  $progress
     * @return VisibleProgress
     */
    public static function visible(array $progress): array
    {
        unset($progress['internal']);

        return $progress;
    }

    public static function finished(string $status): bool
    {
        return $status === self::COMPLETED || $status === self::FAILED;
    }

    /** Takes the server's transfer slot for this transfer; false while another one holds it. */
    public static function acquire(Server $server, string $id): bool
    {
        return Cache::add(self::slotKey($server), $id, self::SLOT_SECONDS) || Cache::get(self::slotKey($server)) === $id;
    }

    /** The transfer that holds the server's slot, or null. */
    public static function holder(Server $server): ?string
    {
        $holder = Cache::get(self::slotKey($server));

        return is_string($holder) ? $holder : null;
    }

    /** Frees the slot, only when this transfer holds it. */
    public static function release(Server $server, string $id): void
    {
        if (self::holder($server) === $id) {
            Cache::forget(self::slotKey($server));
        }
    }

    private static function key(Server $server, string $id): string
    {
        return 'worlds:transfer:'.$server->uuid.':'.$id;
    }

    private static function slotKey(Server $server): string
    {
        return 'worlds:slot:'.$server->uuid;
    }
}
