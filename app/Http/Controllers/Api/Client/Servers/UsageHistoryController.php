<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\QueryParam;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Http\Requests\Api\Client\Servers\GetUsageHistoryRequest;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\UsageHistory\UsageHistory;

#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Server Overview', 'Inspect and control an accessible server.')]
class UsageHistoryController extends ClientApiController
{
    public const string RESOURCE_NAME = 'server_usage_history';

    private const array EXAMPLE = [
        'object' => self::RESOURCE_NAME,
        'attributes' => [
            'range' => '24h',
            'bucket_seconds' => 300,
            'from' => '2026-12-08T12:00:00+00:00',
            'to' => '2026-12-09T12:02:31+00:00',
            'points' => [
                [
                    'at' => '2026-12-09T11:50:00+00:00',
                    'cpu' => 37.5,
                    'memory_bytes' => 1503238553,
                    'disk_bytes' => 3435973836,
                    'network_rx_bytes_per_second' => 48234,
                    'network_tx_bytes_per_second' => 9812,
                    'players' => 3,
                ],
                [
                    'at' => '2026-12-09T11:55:00+00:00',
                    'cpu' => 41.2,
                    'memory_bytes' => 1528823808,
                    'disk_bytes' => 3435982848,
                    'network_rx_bytes_per_second' => 51002,
                    'network_tx_bytes_per_second' => 10240,
                    'players' => 4,
                ],
            ],
        ],
    ];

    public function __construct(private readonly UsageHistory $history) {}

    /**
     * The server's resource use over the last day, week or month.
     */
    #[Endpoint('Get server usage history', 'Returns the resource use of the server over the last 24 hours (5-minute points), 7 days (hourly points) or 30 days (4-hour points). The panel samples running servers once a minute; a stretch while the server was stopped has no point. Cached for a minute.')]
    #[QueryParam('range', 'string', 'The time to cover: `24h` (the default), `7d` or `30d`.', required: false, example: '24h', enum: ['24h', '7d', '30d'])]
    #[ScribeResponse(self::EXAMPLE, description: 'Usage history returned.')]
    #[ResponseField('object', 'string', 'Always `server_usage_history`.', example: self::RESOURCE_NAME)]
    #[ResponseField('attributes.range', 'string', 'The range the points cover.', example: '24h', enum: ['24h', '7d', '30d'])]
    #[ResponseField('attributes.bucket_seconds', 'integer', 'The seconds each point covers, starting at its `at`.', example: 300)]
    #[ResponseField('attributes.from', 'string', 'The start of the range (ISO 8601).', example: '2026-12-08T12:00:00+00:00')]
    #[ResponseField('attributes.to', 'string', 'The end of the range, now (ISO 8601).', example: '2026-12-09T12:02:31+00:00')]
    #[ResponseField('attributes.points', description: 'The points that have samples, oldest first.')]
    #[ResponseField('attributes.points[].at', 'string', 'The start of the stretch the point covers (ISO 8601).')]
    #[ResponseField('attributes.points[].cpu', 'number', 'Average CPU load in percent of one core.')]
    #[ResponseField('attributes.points[].memory_bytes', 'integer', 'Average memory use in bytes.')]
    #[ResponseField('attributes.points[].disk_bytes', 'integer', 'Disk use in bytes at the end of the stretch.')]
    #[ResponseField('attributes.points[].network_rx_bytes_per_second', 'integer', 'Average bytes received per second while running.')]
    #[ResponseField('attributes.points[].network_tx_bytes_per_second', 'integer', 'Average bytes sent per second while running.')]
    #[ResponseField('attributes.points[].players', 'integer', 'The most players online, or null when the game cannot be asked.', nullable: true)]
    public function __invoke(GetUsageHistoryRequest $request, Server $server): JsonResponse
    {
        return new JsonResponse([
            'object' => self::RESOURCE_NAME,
            'attributes' => $this->history->read($server, $request->range()),
        ]);
    }
}
