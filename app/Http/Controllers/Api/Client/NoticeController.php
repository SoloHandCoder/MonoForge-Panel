<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Knuckles\Scribe\Attributes\UrlParam;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Http\Resources\Api\Client\NoticeFeedResource;
use Pterodactyl\Models\Announcement;
use Pterodactyl\Services\Maintenance\MaintenanceNotices;

#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Notices', 'Announcements and notices the panel shows the authenticated user.')]
class NoticeController extends ClientApiController
{
    public const array FEED_EXAMPLE = [
        'object' => NoticeFeedResource::RESOURCE_NAME,
        'attributes' => [
            'announcements' => [[
                'id' => 1,
                'title' => 'Scheduled maintenance',
                'body' => 'The panel restarts at 18:00 UTC for about ten minutes.',
                'level' => 'warning',
                'dismissible' => true,
                'starts_at' => '2026-11-15T17:00:00+00:00',
                'ends_at' => '2026-11-15T18:30:00+00:00',
                'updated_at' => '2026-11-15T12:00:00+00:00',
            ]],
            'notices' => [[
                'id' => 1,
                'level' => 'danger',
                'title' => 'Low balance',
                'body' => 'Your balance runs out in two days.',
                'action_label' => 'Top up',
                'action_url' => '/account/billing',
                'kind' => 'billing.low_balance',
                'created_at' => '2026-11-15T12:00:00+00:00',
            ]],
            'maintenance' => [[
                'id' => 2,
                'title' => 'EU hardware upgrade',
                'message' => 'Servers on the upgraded machine are offline for about an hour.',
                'scope' => 'nodes',
                'status' => 'planned',
                'starts_at' => '2026-11-16T02:00:00+00:00',
                'ends_at' => '2026-11-16T03:00:00+00:00',
                'servers' => ['Survival'],
                'updated_at' => '2026-11-15T12:00:00+00:00',
            ]],
        ],
    ];

    /**
     * The active announcements and the user's unread notices.
     */
    #[Endpoint('List notices', 'Returns the active announcements, the unread notices of the authenticated user, and the planned maintenance that affects the user from 24 hours before it starts until it ends.')]
    #[ScribeResponse(self::FEED_EXAMPLE, description: 'Notices returned.')]
    #[ResponseField('attributes.announcements[].starts_at', 'string', 'When the announcement starts showing; null shows it from now.', nullable: true)]
    #[ResponseField('attributes.announcements[].ends_at', 'string', 'When the announcement stops showing; null keeps it until removed.', nullable: true)]
    #[ResponseField('attributes.notices[].action_label', 'string', 'The label of the notice button, or null without one.', nullable: true)]
    #[ResponseField('attributes.notices[].action_url', 'string', 'Where the notice button leads, or null without one.', nullable: true)]
    #[ResponseField('attributes.notices[].kind', 'string', 'What raised the notice (one unread notice per kind), or null.', nullable: true)]
    #[ResponseField('attributes.maintenance', description: 'Planned maintenance of the whole panel, or of the machines the user has servers on (servers names them), from 24 hours before it starts until it ends; empty while maintenance notices are off.')]
    #[ResponseField('attributes.maintenance[].scope', 'string', 'panel when the whole panel is down, nodes when only some servers are.', enum: ['panel', 'nodes'])]
    #[ResponseField('attributes.maintenance[].status', 'string', 'planned before the start, in_progress until the end.', enum: ['planned', 'in_progress'])]
    #[ResponseField('attributes.maintenance[].servers', 'string[]', "The names of the user's servers the maintenance takes down; empty for the whole panel.")]
    #[ResponseField('attributes.maintenance[].updated_at', 'string', 'When the maintenance was last changed, which shows a dismissed banner again.', nullable: true)]
    public function index(ClientApiRequest $request, MaintenanceNotices $maintenance): NoticeFeedResource
    {
        return NoticeFeedResource::make([
            'announcements' => Announcement::showing(),
            'notices' => $request->user()->notices()->unread()->latest('id')->get(),
            'maintenance' => $maintenance->forUser($request->user()),
        ]);
    }

    /**
     * Mark one of the user's notices read, which hides it.
     */
    #[Endpoint('Mark notice read', "Marks one of the authenticated user's notices read so the panel stops showing it.")]
    #[UrlParam('notice', 'integer', 'The ID of the notice.', example: 1)]
    #[ScribeResponse(status: 204, description: 'Notice marked read.')]
    public function read(ClientApiRequest $request, int $notice): JsonResponse
    {
        $model = $request->user()->notices()->findOrFail($notice);

        if ($model->read_at === null) {
            $model->forceFill(['read_at' => now()])->save();
        }

        return new JsonResponse([], JsonResponse::HTTP_NO_CONTENT);
    }
}
