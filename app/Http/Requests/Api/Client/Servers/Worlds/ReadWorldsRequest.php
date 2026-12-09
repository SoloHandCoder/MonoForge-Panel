<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Worlds;

use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Models\Server;

/** Seeing the worlds and a transfer's progress needs either world permission. */
class ReadWorldsRequest extends ClientApiRequest
{
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);

        return $this->user()->can(Permissions::WorldDownload->value, $server)
            || $this->user()->can(Permissions::WorldUpload->value, $server);
    }

    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [];
    }
}
