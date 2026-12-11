<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Maintenance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\MaintenanceWindow;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Status\PublicStatusService;

/**
 * Who sees which planned maintenance (the `maintenance-notices` feature):
 *
 * - the panel's banner, from BANNER_HOURS before the start until the end: panel-wide windows for
 *   everyone (the sign-in pages too), node windows for the users with a server on one of the nodes,
 *   naming those servers (never a node, address or host name);
 * - the public status page, every window that has not ended, naming nodes by the display name the
 *   status page gives them, and leaving out windows whose nodes it does not show.
 *
 * The windows are one cached read; a user's servers are only looked up while a node window is in
 * banner range. While the feature is off nobody sees any of it, and the data is kept.
 *
 * @phpstan-type MaintenanceBanner array{id: int, title: string, message: string, scope: string, status: 'planned'|'in_progress'|'ended', starts_at: string, ends_at: string, servers: list<string>, updated_at: string|null}
 * @phpstan-type StatusMaintenance array{id: int, title: string, message: string, scope: string, status: 'planned'|'in_progress'|'ended', starts_at: string, ends_at: string, nodes: list<string>}
 */
final class MaintenanceNotices
{
    public const string FEATURE = 'maintenance-notices';

    /** How long before the start the panel's banner shows. */
    public const int BANNER_HOURS = 24;

    public static function enabled(): bool
    {
        return Features::on(self::FEATURE);
    }

    /** Clears what shows a window: the cached windows and the public status page. */
    public static function forget(): void
    {
        MaintenanceWindow::forgetCache();
        rescue(fn (): bool => Cache::forget(PublicStatusService::CACHE_KEY), report: false);
    }

    /**
     * The windows in banner range that affect the user, with the user's servers on the affected nodes.
     *
     * @return list<MaintenanceBanner>
     */
    public function forUser(User $user): array
    {
        $windows = $this->bannerWindows();
        $nodeIds = [];
        foreach ($windows as $window) {
            if (! $window->isPanelWide()) {
                $nodeIds = [...$nodeIds, ...$window->nodeIds()];
            }
        }

        /** @var array<int, list<string>> $serversByNode */
        $serversByNode = [];
        if ($nodeIds !== []) {
            // Plain rows: only the name and node of each server are needed.
            $servers = $user->accessibleServers()
                ->toBase()
                ->select(['servers.id', 'servers.name', 'servers.node_id'])
                ->whereIn('servers.node_id', array_values(array_unique($nodeIds)))
                ->orderBy('servers.name')
                ->get();
            foreach ($servers as $server) {
                $node = $server->node_id ?? null;
                $name = $server->name ?? null;
                if (is_numeric($node) && is_string($name)) {
                    $serversByNode[(int) $node][] = $name;
                }
            }
        }

        $banners = [];
        foreach ($windows as $window) {
            if ($window->isPanelWide()) {
                $banners[] = $this->banner($window, []);

                continue;
            }

            $names = [];
            foreach ($window->nodeIds() as $id) {
                $names = [...$names, ...($serversByNode[$id] ?? [])];
            }

            if ($names !== []) {
                $banners[] = $this->banner($window, $names);
            }
        }

        return $banners;
    }

    /**
     * The panel-wide windows in banner range, for the sign-in pages.
     *
     * @return list<MaintenanceBanner>
     */
    public function forPublic(): array
    {
        $banners = [];
        foreach ($this->bannerWindows() as $window) {
            if ($window->isPanelWide()) {
                $banners[] = $this->banner($window, []);
            }
        }

        return $banners;
    }

    /**
     * Every window that has not ended, for the status page, nodes by their status page name.
     *
     * @param  array<int, string>  $nodeNames  the nodes the status page shows, by id
     * @return list<StatusMaintenance>
     */
    public function forStatusPage(array $nodeNames): array
    {
        if (! self::enabled()) {
            return [];
        }

        $rows = [];
        foreach (MaintenanceWindow::unended() as $window) {
            $names = [];
            foreach ($window->nodeIds() as $id) {
                if (isset($nodeNames[$id])) {
                    $names[] = $nodeNames[$id];
                }
            }

            if (! $window->isPanelWide() && $names === []) {
                continue;
            }

            $rows[] = [
                'id' => $window->id,
                'title' => $window->title,
                'message' => $window->message,
                'scope' => $window->scope,
                'status' => $window->status(),
                'starts_at' => $window->starts_at->toAtomString(),
                'ends_at' => $window->ends_at->toAtomString(),
                'nodes' => $window->isPanelWide() ? [] : $names,
            ];
        }

        return $rows;
    }

    /**
     * What is under maintenance right now: the whole panel (and with it every node), and the
     * nodes of the windows in progress.
     *
     * @return array{panel: bool, nodes: array<int, true>}
     */
    public function inProgress(): array
    {
        $panel = false;
        $nodes = [];
        if (! self::enabled()) {
            return ['panel' => $panel, 'nodes' => $nodes];
        }

        foreach (MaintenanceWindow::unended() as $window) {
            if ($window->status() !== 'in_progress') {
                continue;
            }

            if ($window->isPanelWide()) {
                $panel = true;

                continue;
            }

            foreach ($window->nodeIds() as $id) {
                $nodes[$id] = true;
            }
        }

        return ['panel' => $panel, 'nodes' => $nodes];
    }

    /**
     * @return list<MaintenanceWindow>
     */
    private function bannerWindows(): array
    {
        if (! self::enabled()) {
            return [];
        }

        $from = CarbonImmutable::now()->addHours(self::BANNER_HOURS);

        return array_values(MaintenanceWindow::unended()->filter(fn (MaintenanceWindow $window): bool => $window->starts_at->lessThanOrEqualTo($from))->all());
    }

    /**
     * @param  list<string>  $servers
     * @return MaintenanceBanner
     */
    private function banner(MaintenanceWindow $window, array $servers): array
    {
        return [
            'id' => $window->id,
            'title' => $window->title,
            'message' => $window->message,
            'scope' => $window->scope,
            'status' => $window->status(),
            'starts_at' => $window->starts_at->toAtomString(),
            'ends_at' => $window->ends_at->toAtomString(),
            'servers' => $servers,
            'updated_at' => $window->updated_at?->toAtomString(),
        ];
    }
}
