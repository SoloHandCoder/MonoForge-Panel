<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Resources\Api\Admin;

use Illuminate\Http\Request;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Models\MaintenanceWindow;
use Pterodactyl\Models\Node;

/**
 * @extends AdminResource<MaintenanceWindow>
 */
#[ResponseField('scope', example: 'nodes', enum: MaintenanceWindow::SCOPES)]
#[ResponseField('status', example: 'planned', enum: ['planned', 'in_progress', 'ended'])]
#[ResponseField('starts_at', example: '2026-11-16T02:00:00+00:00')]
#[ResponseField('ends_at', example: '2026-11-16T03:00:00+00:00')]
#[ResponseField('warned_minutes', 'integer', 'The last in-game warning sent, in minutes before the start (30, 10 or 1), or null before the first.', example: 10, nullable: true)]
#[ResponseField('nodes', 'object[]', 'The nodes the window takes down; empty for the whole panel.', schema: ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'integer', 'example' => 1], 'name' => ['type' => 'string', 'example' => 'EU Node 1']]]])]
class MaintenanceWindowResource extends AdminResource
{
    public function resourceName(): string
    {
        return MaintenanceWindow::RESOURCE_NAME;
    }

    public function toArray(Request $request): array
    {
        $window = $this->resource;

        return [
            'id' => $window->id,
            'title' => $window->title,
            'message' => $window->message,
            'scope' => $window->scope,
            'starts_at' => $window->starts_at->toAtomString(),
            'ends_at' => $window->ends_at->toAtomString(),
            'in_game_warnings' => $window->in_game_warnings,
            'warned_minutes' => $window->warned_minutes,
            'status' => $window->status(),
            'nodes' => $window->nodes->map(fn (Node $node): array => ['id' => $node->id, 'name' => $node->name])->values()->all(),
            'created_at' => $this->formatTimestamp($window->created_at),
            'updated_at' => $this->formatTimestamp($window->updated_at),
        ];
    }
}
