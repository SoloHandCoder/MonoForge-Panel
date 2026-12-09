<?php

declare(strict_types=1);

namespace Pterodactyl\Jobs\Worlds;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Worlds\WorldExporter;
use Pterodactyl\Services\Worlds\WorldTransferProgress;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Packs a world into a .zip in the background (WorldExporter), so Wings' compression never
 * holds a web worker, then has the archive deleted an hour later (CleanUpWorldFileJob). The
 * Worlds page polls the progress and gets a signed download link once it is ready. Runs on
 * the "installs" queue, once.
 */
class ExportWorldJob implements ShouldQueue
{
    use Queueable;

    /** Wings' archive timeout (900 s) plus the save before it. */
    public const int TIMEOUT = 960;

    /** How long the archive waits for its download. */
    public const int KEEP_MINUTES = 60;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = self::TIMEOUT;

    public function __construct(
        public readonly int $serverId,
        public readonly int $userId,
        public readonly string $progressId,
        public readonly string $world,
    ) {
        $this->onConnection('installs');
        $this->onQueue((string) config('queue.connections.installs.queue', 'installs'));
    }

    public function handle(WorldExporter $exporter): void
    {
        $server = Server::query()->find($this->serverId);
        if (! $server instanceof Server) {
            return;
        }

        try {
            if (! Features::on('world-transfer')) {
                WorldTransferProgress::update($server, $this->progressId, ['status' => WorldTransferProgress::FAILED, 'message' => 'World upload and download is turned off.']);

                return;
            }

            WorldTransferProgress::update($server, $this->progressId, ['status' => WorldTransferProgress::RUNNING, 'step' => 'compress']);
            $archive = $exporter->export($server, $this->world);

            WorldTransferProgress::update(
                $server,
                $this->progressId,
                ['status' => WorldTransferProgress::COMPLETED, 'step' => 'done', 'file_name' => basename($archive)],
                ['archive' => $archive],
            );
            dispatch(new CleanUpWorldFileJob($server->id, $archive, $this->progressId))->delay(now()->addMinutes(self::KEEP_MINUTES));

            $this->log($server);
        } catch (Throwable $throwable) {
            $visible = $throwable instanceof HttpExceptionInterface && $throwable->getStatusCode() < 500;
            if (! $visible) {
                Log::warning('A world download failed.', ['server' => $server->uuid, 'exception' => $throwable]);
            }

            WorldTransferProgress::update($server, $this->progressId, [
                'status' => WorldTransferProgress::FAILED,
                'message' => $visible ? $throwable->getMessage() : 'The world could not be packed. Check that the server has free disk space and try again.',
            ]);
        } finally {
            WorldTransferProgress::release($server, $this->progressId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $server = Server::query()->find($this->serverId);
        if ($server instanceof Server) {
            $progress = WorldTransferProgress::get($server, $this->progressId);
            if ($progress !== null && ! WorldTransferProgress::finished($progress['status'])) {
                WorldTransferProgress::update($server, $this->progressId, ['status' => WorldTransferProgress::FAILED, 'message' => 'The download stopped before it was ready. Please try again.']);
            }

            WorldTransferProgress::release($server, $this->progressId);
        }
    }

    private function log(Server $server): void
    {
        $activity = Activity::event('server:world.download')->subject($server)->property(['world' => $this->world]);

        $user = User::query()->find($this->userId);
        if ($user instanceof User) {
            $activity->actor($user);
        }

        $activity->log();
    }
}
