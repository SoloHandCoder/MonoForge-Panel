<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Admin\Maintenance;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\QueryParam;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseFromResource;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Admin\AdminApiController;
use Pterodactyl\Http\Requests\Api\Admin\Maintenance\DeleteMaintenanceWindowRequest;
use Pterodactyl\Http\Requests\Api\Admin\Maintenance\EndMaintenanceWindowRequest;
use Pterodactyl\Http\Requests\Api\Admin\Maintenance\GetMaintenanceWindowsRequest;
use Pterodactyl\Http\Requests\Api\Admin\Maintenance\StoreMaintenanceWindowRequest;
use Pterodactyl\Http\Requests\Api\Admin\Maintenance\UpdateMaintenanceWindowRequest;
use Pterodactyl\Http\Resources\Api\Admin\MaintenanceWindowResource;
use Pterodactyl\Http\Resources\Api\ApiResourceCollection;
use Pterodactyl\Models\MaintenanceWindow;
use Pterodactyl\Services\Maintenance\MaintenanceNotices;

#[Group('Admin API', 'Root administrator endpoints for managing panel configuration and resources.')]
#[Subgroup('Maintenance', 'Plan maintenance windows: a banner with a countdown for the affected players, a line on the status page and optional in-game warnings.')]
class MaintenanceWindowController extends AdminApiController
{
    /**
     * List maintenance windows.
     */
    #[Endpoint('List maintenance windows', 'Returns a paginated list of maintenance windows, latest start first, with whether each is planned, in progress or ended.')]
    #[QueryParam('page', 'integer', 'Page number to return.', required: false, example: 1)]
    #[QueryParam('per_page', 'integer', 'Results to return per page.', required: false, example: 50)]
    #[ResponseFromResource(MaintenanceWindowResource::class, MaintenanceWindow::class, description: 'Maintenance windows returned.', collection: true, resourceKey: MaintenanceWindow::RESOURCE_NAME, paginate: 50)]
    public function index(GetMaintenanceWindowsRequest $request): ApiResourceCollection
    {
        $windows = MaintenanceWindow::query()->with('nodes')->latest('starts_at')->latest('id')->paginate($request->perPage());

        return MaintenanceWindowResource::collection($windows);
    }

    /**
     * Show maintenance window.
     */
    #[Endpoint('Get maintenance window', 'Returns a single maintenance window by ID.')]
    #[ResponseFromResource(MaintenanceWindowResource::class, MaintenanceWindow::class, description: 'Maintenance window returned.', resourceKey: MaintenanceWindow::RESOURCE_NAME)]
    public function show(GetMaintenanceWindowsRequest $request, MaintenanceWindow $maintenance): MaintenanceWindowResource
    {
        return MaintenanceWindowResource::make($maintenance->load('nodes'));
    }

    /**
     * Create maintenance window.
     */
    #[Endpoint('Create maintenance window', 'Plans maintenance of the whole panel or of some nodes. The affected players see a banner with a countdown from 24 hours before the start, the status page lists it, and with in_game_warnings the running servers on the affected nodes are warned 30, 10 and 1 minutes before the start. It ends by itself at ends_at.')]
    #[BodyParam('title', 'string', 'What players read as the banner title and in the in-game warning. At most 191 characters.', example: 'Hardware upgrade')]
    #[BodyParam('message', 'string', 'The banner and status page text. At most 2000 characters.', example: 'Servers on EU Node 1 are offline for about an hour.')]
    #[BodyParam('scope', 'string', 'panel for the whole panel, nodes for the nodes listed in nodes.', example: 'nodes', enum: MaintenanceWindow::SCOPES)]
    #[BodyParam('nodes', 'integer[]', 'The IDs of the nodes the window takes down; required (1 to 100) for scope nodes, ignored for panel.', required: false, example: [1])]
    #[BodyParam('starts_at', 'string', 'When the maintenance starts (ISO 8601).', example: '2026-11-16T02:00:00+00:00')]
    #[BodyParam('ends_at', 'string', 'When it ends by itself (ISO 8601): after starts_at and now, at most 14 days after the start.', example: '2026-11-16T03:00:00+00:00')]
    #[BodyParam('in_game_warnings', 'boolean', 'Warn the players on the running servers of the affected nodes 30, 10 and 1 minutes before the start. Defaults to false.', required: false, example: true)]
    #[ResponseFromResource(MaintenanceWindowResource::class, MaintenanceWindow::class, status: 201, description: 'Maintenance window created.', resourceKey: MaintenanceWindow::RESOURCE_NAME)]
    public function store(StoreMaintenanceWindowRequest $request): JsonResponse
    {
        $window = DB::transaction(function () use ($request): MaintenanceWindow {
            $window = MaintenanceWindow::query()->create($request->windowAttributes());
            $window->nodes()->sync($request->nodeIds());

            return $window;
        });

        MaintenanceNotices::forget();

        Activity::event('admin:maintenance.create')
            ->property('title', $window->title)
            ->log();

        return MaintenanceWindowResource::make($window->load('nodes'))->respond(Response::HTTP_CREATED);
    }

    /**
     * Update maintenance window.
     */
    #[Endpoint('Update maintenance window', 'Updates a maintenance window. Moving its start sends the in-game warnings again for the new time; players who dismissed its banner see it again.')]
    #[BodyParam('title', 'string', 'What players read as the banner title and in the in-game warning. At most 191 characters.', example: 'Hardware upgrade')]
    #[BodyParam('message', 'string', 'The banner and status page text. At most 2000 characters.', example: 'Servers on EU Node 1 are offline for about an hour.')]
    #[BodyParam('scope', 'string', 'panel for the whole panel, nodes for the nodes listed in nodes.', example: 'nodes', enum: MaintenanceWindow::SCOPES)]
    #[BodyParam('nodes', 'integer[]', 'The IDs of the nodes the window takes down; required (1 to 100) for scope nodes, ignored for panel.', required: false, example: [1])]
    #[BodyParam('starts_at', 'string', 'When the maintenance starts (ISO 8601).', example: '2026-11-16T02:00:00+00:00')]
    #[BodyParam('ends_at', 'string', 'When it ends by itself (ISO 8601): after starts_at and now, at most 14 days after the start.', example: '2026-11-16T03:00:00+00:00')]
    #[BodyParam('in_game_warnings', 'boolean', 'Warn the players on the running servers of the affected nodes 30, 10 and 1 minutes before the start. Defaults to false.', required: false, example: true)]
    #[ResponseFromResource(MaintenanceWindowResource::class, MaintenanceWindow::class, description: 'Maintenance window updated.', resourceKey: MaintenanceWindow::RESOURCE_NAME)]
    public function update(UpdateMaintenanceWindowRequest $request, MaintenanceWindow $maintenance): MaintenanceWindowResource
    {
        DB::transaction(function () use ($request, $maintenance): void {
            $maintenance->fill($request->windowAttributes());
            if ($maintenance->isDirty('starts_at') || ($maintenance->isDirty('in_game_warnings') && $maintenance->in_game_warnings)) {
                $maintenance->warned_minutes = null;
            }

            // A dismissed banner is remembered per update, so an edited window shows again.
            $maintenance->touch();
            $maintenance->nodes()->sync($request->nodeIds());
        });

        MaintenanceNotices::forget();

        Activity::event('admin:maintenance.update')
            ->property('title', $maintenance->title)
            ->log();

        return MaintenanceWindowResource::make($maintenance->load('nodes'));
    }

    /**
     * End maintenance window now.
     */
    #[Endpoint('End maintenance window', 'Ends a window now: one in progress ends, a planned one is called off. Its banner and status page entry go away and no more in-game warnings are sent. The window stays in the list.')]
    #[ResponseFromResource(MaintenanceWindowResource::class, MaintenanceWindow::class, description: 'Maintenance window ended.', resourceKey: MaintenanceWindow::RESOURCE_NAME)]
    public function end(EndMaintenanceWindowRequest $request, MaintenanceWindow $maintenance): MaintenanceWindowResource
    {
        if ($maintenance->status() !== 'ended') {
            $now = CarbonImmutable::now();
            $maintenance->forceFill([
                'starts_at' => $maintenance->starts_at->greaterThan($now) ? $now : $maintenance->starts_at,
                'ends_at' => $now,
            ])->save();

            MaintenanceNotices::forget();

            Activity::event('admin:maintenance.end')
                ->property('title', $maintenance->title)
                ->log();
        }

        return MaintenanceWindowResource::make($maintenance->load('nodes'));
    }

    /**
     * Delete maintenance window.
     */
    #[Endpoint('Delete maintenance window', 'Deletes a maintenance window, which stops showing it at once.')]
    #[ScribeResponse(status: 204, description: 'Maintenance window deleted.')]
    public function destroy(DeleteMaintenanceWindowRequest $request, MaintenanceWindow $maintenance): Response
    {
        $maintenance->delete();

        MaintenanceNotices::forget();

        Activity::event('admin:maintenance.delete')
            ->property('title', $maintenance->title)
            ->log();

        return $this->returnNoContent();
    }
}
