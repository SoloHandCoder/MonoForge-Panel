<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Alerts;

use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Models\Server;

/**
 * Crash alerts go to the server's owner, so only the owner (or a root administrator) sees and
 * changes where they go; subusers get 403 whatever their permissions.
 */
class ServerAlertsRequest extends ClientApiRequest
{
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);
        $user = $this->user();

        return $user->root_admin || $server->owner_id === $user->id;
    }
}
