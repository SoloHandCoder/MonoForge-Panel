<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Admin\Servers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Exceptions\ServerPages\ServerOfTheWeekException;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Admin\AdminApiController;
use Pterodactyl\Http\Requests\Api\Admin\Servers\ClearServerOfTheWeekRequest;
use Pterodactyl\Http\Requests\Api\Admin\Servers\FeatureServerOfTheWeekRequest;
use Pterodactyl\Http\Requests\Api\Admin\Servers\GetServerOfTheWeekRequest;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Share\ServerOfTheWeekPick;
use Pterodactyl\Services\ServerPages\ServerOfTheWeek;

/**
 * The server of the week as administrators see it: this week's pick and the history, featuring a
 * server by hand (Admin > Servers > Manage) and clearing the slot. Reading and clearing stay
 * open while the feature is off; featuring a server tells its owner, so it needs the feature on.
 */
#[Group('Admin API', 'Root administrator endpoints for managing panel configuration and resources.')]
#[Subgroup('Servers', 'Create, update, retrieve, and operate servers.')]
class ServerOfTheWeekController extends AdminApiController
{
    private const array PICK_SCHEMA = [
        'type' => 'object',
        'required' => ['id', 'server_id', 'name', 'slug', 'url', 'week_start', 'source', 'votes', 'picked_by', 'ended_at', 'created_at'],
        'properties' => [
            'id' => ['type' => 'integer', 'example' => 12],
            'server_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'The id of the server, or null when it was deleted.', 'example' => 42],
            'name' => ['type' => 'string', 'description' => 'The server name when it was picked.', 'example' => 'Skyblock Island'],
            'slug' => ['type' => 'string', 'description' => 'The public page address after /s/ when it was picked.', 'example' => 'skyblock'],
            'url' => ['type' => 'string', 'nullable' => true, 'description' => 'The full address of the public page, or null when the page was deleted.', 'example' => 'https://panel.example.com/s/skyblock'],
            'week_start' => ['type' => 'string', 'description' => 'The Monday of the week the pick is for, as YYYY-MM-DD.', 'example' => '2026-12-07'],
            'source' => ['type' => 'string', 'enum' => ['auto', 'admin'], 'description' => 'auto when picked from the votes, admin when an administrator picked it.', 'example' => 'auto'],
            'votes' => ['type' => 'integer', 'nullable' => true, 'description' => 'The votes of the 7 days before the week, for an automatic pick; null for an administrator pick.', 'example' => 57],
            'picked_by' => ['type' => 'string', 'nullable' => true, 'description' => 'The username of the administrator who picked it, or null.', 'example' => null],
            'ended_at' => ['type' => 'string', 'nullable' => true, 'description' => 'When an administrator cleared or replaced the pick before its week was over, or null.', 'example' => null],
            'created_at' => ['type' => 'string', 'nullable' => true, 'description' => 'When it was picked.', 'example' => '2026-12-07T00:00:12+00:00'],
        ],
    ];

    private const array PICK_EXAMPLE = [
        'id' => 12,
        'server_id' => 42,
        'name' => 'Skyblock Island',
        'slug' => 'skyblock',
        'url' => 'https://panel.example.com/s/skyblock',
        'week_start' => '2026-12-07',
        'source' => 'auto',
        'votes' => 57,
        'picked_by' => null,
        'ended_at' => null,
        'created_at' => '2026-12-07T00:00:12+00:00',
    ];

    private const array ADMIN_PICK_EXAMPLE = [
        ...self::PICK_EXAMPLE,
        'id' => 13,
        'source' => 'admin',
        'votes' => null,
        'picked_by' => 'admin',
        'created_at' => '2026-12-09T14:20:00+00:00',
    ];

    private const array HISTORY_SCHEMA = [
        'type' => 'array',
        'description' => 'The latest picks, newest first, cleared and replaced ones included (at most 26).',
        'items' => self::PICK_SCHEMA,
    ];

    private const array NOT_LISTED_ERROR = [
        'errors' => [
            [
                'code' => 'ServerOfTheWeekException',
                'status' => '422',
                'detail' => ServerOfTheWeekException::NOT_LISTED_MESSAGE,
            ],
        ],
    ];

    public function __construct(private readonly ServerOfTheWeek $serverOfTheWeek) {}

    #[Endpoint('Get the server of the week', "Returns this week's server of the week (null when the week has no pick or it was cleared) and the history of picks. The current pick is shown on the discovery page and the homepage only while its public page is listed.")]
    #[ResponseField('week_start', 'string', 'The Monday the current week began, as YYYY-MM-DD in the panel timezone.')]
    #[ResponseField('current', 'object', "This week's pick, or null.", nullable: true, schema: [...self::PICK_SCHEMA, 'nullable' => true])]
    #[ResponseField('history', 'object[]', 'The latest picks, newest first.', schema: self::HISTORY_SCHEMA)]
    #[ScribeResponse(['week_start' => '2026-12-07', 'current' => self::PICK_EXAMPLE, 'history' => [self::PICK_EXAMPLE]], description: 'Server of the week returned.')]
    public function index(GetServerOfTheWeekRequest $request): JsonResponse
    {
        $history = [];
        foreach ($this->serverOfTheWeek->history() as $pick) {
            $history[] = $this->pick($pick);
        }

        $current = $this->serverOfTheWeek->current();

        return new JsonResponse([
            'week_start' => ServerOfTheWeek::weekStart()->toDateString(),
            'current' => $current instanceof ServerOfTheWeekPick ? $this->pick($current->load(['picker', 'page'])) : null,
            'history' => $history,
        ]);
    }

    #[Endpoint('Feature a server as the server of the week', "Makes the server the server of the week until next Monday, replacing this week's pick, and tells its owner. Its public page must be listed on the discovery page (published, listed by its owner, not hidden, and the server installed and not suspended).")]
    #[ResponseField('id', 'integer', 'The id of the pick.')]
    #[ResponseField('server_id', 'integer', 'The id of the server.', nullable: true)]
    #[ResponseField('name', 'string', 'The server name.')]
    #[ResponseField('slug', 'string', 'The public page address after /s/.')]
    #[ResponseField('url', 'string', 'The full address of the public page.', nullable: true)]
    #[ResponseField('week_start', 'string', 'The Monday of the week the pick is for, as YYYY-MM-DD.')]
    #[ResponseField('source', 'string', 'Always admin.', enum: ['auto', 'admin'])]
    #[ResponseField('votes', 'integer', 'Always null for an administrator pick.', nullable: true)]
    #[ResponseField('picked_by', 'string', 'The username of the administrator.', nullable: true)]
    #[ResponseField('ended_at', 'string', 'Always null.', nullable: true)]
    #[ResponseField('created_at', 'string', 'When it was picked.', nullable: true)]
    #[ScribeResponse(self::ADMIN_PICK_EXAMPLE, description: 'Server featured.')]
    #[ScribeResponse(self::NOT_LISTED_ERROR, status: 422, description: 'The server has no public page listed on the discovery page.')]
    public function store(FeatureServerOfTheWeekRequest $request, Server $server): JsonResponse
    {
        $admin = $request->user();
        $pick = $this->serverOfTheWeek->pick($server, $admin);

        Activity::event('admin:server-of-the-week.pick')
            ->subject($server)
            ->property('name', $pick->name)
            ->property('slug', $pick->slug)
            ->log();

        return new JsonResponse($this->pick($pick->setRelation('picker', $admin)));
    }

    #[Endpoint('Clear the server of the week', 'Empties the featured slot until next Monday, when the next server of the week is picked from the votes. The pick stays in the history.')]
    #[ScribeResponse(status: 204, description: 'Server of the week cleared.')]
    public function destroy(ClearServerOfTheWeekRequest $request): Response
    {
        $cleared = $this->serverOfTheWeek->clear();

        if ($cleared instanceof ServerOfTheWeekPick) {
            Activity::event('admin:server-of-the-week.clear')
                ->property('name', $cleared->name)
                ->property('slug', $cleared->slug)
                ->log();
        }

        return $this->returnNoContent();
    }

    /**
     * @return array{id: int, server_id: int|null, name: string, slug: string, url: string|null, week_start: string, source: 'auto'|'admin', votes: int|null, picked_by: string|null, ended_at: string|null, created_at: string|null}
     */
    private function pick(ServerOfTheWeekPick $pick): array
    {
        $page = $pick->server_page_id === null ? null : $pick->page;

        return [
            'id' => $pick->id,
            'server_id' => $pick->server_id,
            'name' => $pick->name,
            'slug' => $pick->slug,
            'url' => $page?->url(),
            'week_start' => $pick->week_start->toDateString(),
            'source' => $pick->source === ServerOfTheWeekPick::SOURCE_ADMIN ? 'admin' : 'auto',
            'votes' => $pick->votes,
            'picked_by' => $pick->picker?->username,
            'ended_at' => $pick->ended_at?->toAtomString(),
            'created_at' => $pick->created_at?->toAtomString(),
        ];
    }
}
