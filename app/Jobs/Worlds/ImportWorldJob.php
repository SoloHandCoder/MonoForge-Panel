<?php

declare(strict_types=1);

namespace Pterodactyl\Jobs\Worlds;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Exceptions\Worlds\WorldTransferException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Activity\ActivityLogService;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Worlds\WorldArchive;
use Pterodactyl\Services\Worlds\WorldImporter;
use Pterodactyl\Services\Worlds\WorldTransferProgress;
use Pterodactyl\Services\Worlds\WorldWorkspace;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Swaps an uploaded world into a server in the background (see WorldImporter): check and
 * extract the .zip, back up, stop the server, swap the world in, and start the server again
 * when it was running.
 *
 * While the backup runs or the server stops, the job puts itself back on the queue instead of
 * sleeping; where it is between runs is kept with its progress. Any exception ends it, and the
 * upload folder is removed. It runs on the "installs" queue, whose retry_after is above its
 * timeout.
 *
 * @phpstan-import-type WorldPlan from WorldArchive
 */
class ImportWorldJob implements ShouldQueue
{
    use Queueable;

    public const int TIMEOUT = 1000;

    public const int BACKUP_POLL_SECONDS = 15;

    /** How long the backup may take, in seconds. */
    public const int BACKUP_WAIT = 1200;

    public const int STOP_POLL_SECONDS = 5;

    /** How long the server may take to stop, in seconds. */
    public const int STOP_WAIT = 180;

    public const string NO_BACKUP_MESSAGE = 'A backup could not be made (no free backup slot), so the world was not replaced. Free a backup slot, keep the old world as a copy, or confirm replacing it without a backup.';

    /** Enough runs for the backup and stop waits; any exception still ends the job at once. */
    public int $tries = 150;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = self::TIMEOUT;

    public function __construct(
        public readonly int $serverId,
        public readonly int $userId,
        public readonly string $progressId,
        public readonly string $upload,
        public readonly string $mode,
        public readonly string $world,
        public readonly bool $keepOld,
        public readonly bool $backup,
        public readonly bool $confirmedWithoutBackup,
    ) {
        $this->onConnection('installs');
        $this->onQueue((string) config('queue.connections.installs.queue', 'installs'));
    }

    public function handle(WorldImporter $importer, WorldWorkspace $workspace): void
    {
        $server = Server::query()->find($this->serverId);
        $progress = $server instanceof Server ? WorldTransferProgress::get($server, $this->progressId) : null;
        if (! $server instanceof Server || $progress === null || WorldTransferProgress::finished($progress['status'])) {
            return;
        }

        if (! WorldTransferProgress::acquire($server, $this->progressId)) {
            WorldTransferProgress::update($server, $this->progressId, ['status' => WorldTransferProgress::FAILED, 'message' => 'Another world transfer is running on this server.']);
            $workspace->remove($server, WorldWorkspace::uploadFolder($this->upload));

            return;
        }

        $state = $progress['internal'];
        $waiting = false;
        try {
            $phase = is_string($state['phase'] ?? null) ? $state['phase'] : 'prepare';

            if ($phase === 'prepare') {
                throw_unless(Features::on('world-transfer'), WorldTransferException::class, 'World upload and download is turned off.');

                $this->progress($server, ['status' => WorldTransferProgress::RUNNING, 'step' => 'check']);
                $workspace->sweep($server, ['upload-'.$this->upload]);
                $state['plan'] = $importer->prepare($server, $this->upload);
                $phase = 'backup';
                $this->progress($server, [], $state = [...$state, 'phase' => $phase]);
            }

            if ($phase === 'backup') {
                if (! $this->backupStep($server, $state)) {
                    $waiting = true;
                    $this->release(self::BACKUP_POLL_SECONDS);

                    return;
                }

                $phase = 'stop';
                $this->progress($server, [], $state = [...$state, 'phase' => $phase]);
            }

            if ($phase === 'stop') {
                if (! $this->stopStep($server, $state)) {
                    $waiting = true;
                    $this->release(self::STOP_POLL_SECONDS);

                    return;
                }

                $this->progress($server, [], $state = [...$state, 'phase' => 'swap']);
            }

            $this->progress($server, ['step' => 'swap']);
            /** @var WorldPlan $plan */
            $plan = $state['plan'];
            $message = $importer->swap($server, $plan, $this->mode, $this->world, $this->keepOld);

            $this->startAgain($server, $state);
            $this->progress($server, ['status' => WorldTransferProgress::COMPLETED, 'step' => 'done', 'message' => $message]);
            $this->log($server, Activity::event($this->mode === WorldImporter::ADD ? 'server:world.add' : 'server:world.replace')->property(['world' => $this->world]));
        } catch (Throwable $throwable) {
            $this->markFailed($server, $throwable);
            $this->startAgain($server, $state);
        } finally {
            if (! $waiting) {
                $workspace->remove($server, WorldWorkspace::uploadFolder($this->upload));
                WorldTransferProgress::release($server, $this->progressId);
            }
        }
    }

    /** A worker that died or timed out: the upload is marked failed and the slot freed. */
    public function failed(?Throwable $exception): void
    {
        $server = Server::query()->find($this->serverId);
        if (! $server instanceof Server) {
            return;
        }

        $progress = WorldTransferProgress::get($server, $this->progressId);
        if ($progress !== null && ! WorldTransferProgress::finished($progress['status'])) {
            WorldTransferProgress::update($server, $this->progressId, ['status' => WorldTransferProgress::FAILED, 'message' => 'The upload stopped before it finished. Check the server files, or restore the backup.']);
        }

        App::make(WorldWorkspace::class)->remove($server, WorldWorkspace::uploadFolder($this->upload));
        WorldTransferProgress::release($server, $this->progressId);
    }

    /**
     * The backup before the swap, one step per run: the first run starts it, later runs check
     * it. True when the swap may go on.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws WorldTransferException when it failed, took too long, or could not be made for a swap that needs it
     */
    private function backupStep(Server $server, array &$state): bool
    {
        if (! $this->backup) {
            $this->progress($server, ['backup' => 'skipped']);

            return true;
        }

        $uuid = $state['backup_uuid'] ?? null;
        if (! is_string($uuid)) {
            try {
                $backup = App::make(InitiatesBackups::class)->initiate($server, 'Before world upload');
            } catch (TooManyBackupsException|TooManyRequestsHttpException) {
                $deletes = $this->mode === WorldImporter::REPLACE && ! $this->keepOld;
                throw_if($deletes && ! $this->confirmedWithoutBackup, WorldTransferException::class, self::NO_BACKUP_MESSAGE);
                $this->progress($server, ['backup' => 'skipped']);

                return true;
            }

            $state = [...$state, 'backup_uuid' => $backup->uuid, 'backup_started' => now()->getTimestamp()];
            $this->progress($server, ['step' => 'backup'], $state);

            return false;
        }

        $backup = $server->backups()->where('uuid', $uuid)->first();
        if ($backup !== null && $backup->completed_at !== null) {
            throw_unless($backup->is_successful, WorldTransferException::class, 'The backup before the upload failed, so the world was not changed.');
            $this->progress($server, ['backup' => 'created']);

            return true;
        }

        $started = is_int($state['backup_started'] ?? null) ? $state['backup_started'] : 0;
        throw_if($backup === null || now()->getTimestamp() - $started >= self::BACKUP_WAIT, WorldTransferException::class, 'The backup before the upload took too long, so the world was not changed.');

        return false;
    }

    /**
     * Stops the server, one check per run. True once it is offline.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws WorldTransferException when it does not stop in time
     * @throws DaemonConnectionException
     */
    private function stopStep(Server $server, array &$state): bool
    {
        $running = (Daemon::server($server)->details()['state'] ?? 'offline') !== 'offline';

        if (! array_key_exists('was_running', $state)) {
            $state = [...$state, 'was_running' => $running, 'stop_requested' => now()->getTimestamp()];
            if ($running) {
                Daemon::server($server)->power('stop');
            }

            $this->progress($server, ['step' => 'stop'], $state);

            return ! $running;
        }

        if (! $running) {
            return true;
        }

        $requested = is_int($state['stop_requested'] ?? null) ? $state['stop_requested'] : 0;
        throw_if(now()->getTimestamp() - $requested >= self::STOP_WAIT, WorldTransferException::class, 'The server did not stop within 3 minutes, so the world was not changed. Stop it yourself and try again.');

        return false;
    }

    /**
     * Starts the server again when the job stopped it.
     *
     * @param  array<string, mixed>  $state
     */
    private function startAgain(Server $server, array $state): void
    {
        if (($state['was_running'] ?? false) !== true) {
            return;
        }

        try {
            Daemon::server($server)->power('start');
        } catch (DaemonConnectionException) {
            // The world is in place; the owner can start it from the console.
        }
    }

    private function markFailed(Server $server, Throwable $exception): void
    {
        $visible = $exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500;
        $message = $visible
            ? $exception->getMessage()
            : 'The upload failed while talking to the server. Nothing was changed if it failed before the swap; otherwise restore the backup.';

        if (! $visible) {
            Log::warning('A world upload failed.', ['server' => $server->uuid, 'exception' => $exception]);
        }

        $this->progress($server, ['status' => WorldTransferProgress::FAILED, 'message' => $message]);
        $this->log($server, Activity::event('server:world.failed')->property(['world' => $this->world, 'reason' => mb_substr($message, 0, 200)]));
    }

    /**
     * @param  array{status?: string, step?: string|null, message?: string|null, backup?: string|null}  $changes
     * @param  array<string, mixed>  $state
     */
    private function progress(Server $server, array $changes, array $state = []): void
    {
        WorldTransferProgress::update($server, $this->progressId, $changes, $state);
    }

    private function log(Server $server, ActivityLogService $activity): void
    {
        $activity->subject($server);

        $user = User::query()->find($this->userId);
        if ($user instanceof User) {
            $activity->actor($user);
        }

        $activity->log();
    }
}
