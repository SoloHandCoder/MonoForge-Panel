<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Worlds;

use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Models\Server;

/**
 * Getting a world upload link needs `world.upload` and, like the file manager's uploads,
 * `file.create` and `file.update`: Wings' signed upload link is not tied to one folder, so
 * whoever holds it could upload any file to the server.
 */
class UploadWorldRequest extends ClientApiRequest
{
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);

        return $this->user()->can(Permissions::WorldUpload->value, $server)
            && $this->user()->can(Permissions::FileCreate->value, $server)
            && $this->user()->can(Permissions::FileUpdate->value, $server);
    }

    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [];
    }
}
