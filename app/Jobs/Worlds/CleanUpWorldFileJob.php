<?php

declare(strict_types=1);

namespace Pterodactyl\Jobs\Worlds;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Worlds\WorldTransferProgress;
use Pterodactyl\Services\Worlds\WorldWorkspace;

/**
 * Deletes a world archive once its download time is over, or an upload folder nobody swapped
 * in, from the server's `.monoforge-worlds` folder. A folder a running upload still uses is left
 * to that upload, which removes it itself. Runs even while the feature is off: it only cleans up.
 */
class CleanUpWorldFileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $serverId,
        public readonly string $path,
        public readonly ?string $progressId = null,
    ) {}

    public function handle(WorldWorkspace $workspace): void
    {
        $server = Server::query()->find($this->serverId);
        if (! $server instanceof Server) {
            return;
        }

        $holder = WorldTransferProgress::holder($server);
        if ($holder !== null && (WorldTransferProgress::get($server, $holder)['internal']['folder'] ?? null) === $this->path) {
            return;
        }

        $workspace->remove($server, $this->path);

        if ($this->progressId !== null) {
            WorldTransferProgress::update($server, $this->progressId, ['message' => 'The download has expired. Download the world again.'], ['archive' => null]);
        }
    }
}
