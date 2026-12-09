<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Worlds;

use Illuminate\Validation\Rule;
use Pterodactyl\Contracts\Http\ClientPermissionsRequest;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Services\Worlds\WorldImporter;

/** Swapping an uploaded world in needs `world.upload`. */
class ImportWorldRequest extends ClientApiRequest implements ClientPermissionsRequest
{
    public function permission(): string
    {
        return Permissions::WorldUpload->value;
    }

    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'upload' => ['required', 'string', 'regex:/^[a-z0-9]{32}$/'],
            'mode' => ['required', 'string', Rule::in([WorldImporter::REPLACE, WorldImporter::ADD])],
            'world' => ['required', 'string', 'max:255'],
            'keep_old' => ['sometimes', 'boolean'],
            'confirm_without_backup' => ['sometimes', 'boolean'],
        ];
    }
}
