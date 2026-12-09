<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Minecraft;

use Pterodactyl\Services\Games\Minecraft\MojangProfiles;

/** Kicking a player: a Minecraft name and an optional one-line reason. */
class KickMinecraftPlayerRequest extends ManageMinecraftPlayersRequest
{
    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'regex:'.MojangProfiles::NAME_PATTERN],
            'reason' => $this->reasonRules(),
        ];
    }
}
