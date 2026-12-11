<?php

declare(strict_types=1);

namespace Pterodactyl\Jobs\Maintenance;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Pterodactyl\Contracts\Servers\ReadsServerStates;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Data\ServerState;
use Pterodactyl\Models\MaintenanceWindow;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Maintenance\MaintenanceNotices;
use Pterodactyl\Services\Maintenance\MaintenanceWarnings;
use Throwable;

/**
 * Warns the players on the servers a maintenance window takes down, through the console (the same
 * path as a command typed in the panel). Only running servers are told: their states come from
 * the shared resource cache, one Wings pool per BATCH servers. A server that does not take the
 * command is skipped without failing the others. Nothing is sent once the feature is off, the
 * window was deleted, called off or has started, or its warnings were switched off.
 */
class SendMaintenanceWarnings implements ShouldQueue
{
    use Queueable;

    public const int BATCH = 100;

    public int $tries = 1;

    public function __construct(public readonly int $windowId, public readonly int $minutesLeft)
    {
        $this->afterCommit();
    }

    public function handle(ReadsServerStates $states, SendsServerCommands $commands): void
    {
        if (! MaintenanceNotices::enabled()) {
            return;
        }

        $window = MaintenanceWindow::query()->with('nodes')->find($this->windowId);
        if (! $window instanceof MaintenanceWindow || ! $window->in_game_warnings || $window->status() !== 'planned') {
            return;
        }

        $nodeIds = $window->nodeIds();
        if (! $window->isPanelWide() && $nodeIds === []) {
            return;
        }

        $text = MaintenanceWarnings::text($window, $this->minutesLeft);

        Server::query()
            ->whereNull('status')
            ->whereDoesntHave('transfer')
            ->when(! $window->isPanelWide(), fn (Builder $query): Builder => $query->whereIn('node_id', $nodeIds))
            ->with(['node', 'egg'])
            ->chunkById(self::BATCH, function (Collection $servers) use ($states, $commands, $text): void {
                /** @var Collection<int, Server> $servers */
                $readings = $states->read($servers);
                foreach ($servers as $server) {
                    $reading = $readings[$server->uuid] ?? null;
                    if (! $reading instanceof ServerState || $reading->state !== 'running') {
                        continue;
                    }

                    $command = MaintenanceWarnings::commandFor($server, $text);
                    if ($command === null) {
                        continue;
                    }

                    try {
                        $commands->send($server, $command);
                    } catch (Throwable) {
                        // The server stopped meanwhile or its node did not answer: the others still get it.
                    }
                }
            });
    }
}
