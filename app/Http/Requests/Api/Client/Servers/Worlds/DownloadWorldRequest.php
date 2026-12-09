<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Worlds;

use Pterodactyl\Contracts\Http\ClientPermissionsRequest;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;

/** Packing a world for download needs `world.download`: it hands out a full copy of the world. */
class DownloadWorldRequest extends ClientApiRequest implements ClientPermissionsRequest
{
    public function permission(): string
    {
        return Permissions::WorldDownload->value;
    }

    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'world' => ['required', 'string', 'max:255'],
        ];
    }
}
