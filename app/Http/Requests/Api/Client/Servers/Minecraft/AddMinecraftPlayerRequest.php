<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Minecraft;

use Pterodactyl\Services\Games\Minecraft\MinecraftPlayerList;
use Pterodactyl\Services\Games\Minecraft\MojangProfiles;

/** Adding to a list: a Minecraft name, or an IP address for the IP bans, and a ban reason. */
class AddMinecraftPlayerRequest extends ManageMinecraftPlayersRequest
{
    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        $name = ['string', 'regex:'.MojangProfiles::NAME_PATTERN];
        $list = $this->route('list');
        if (! is_string($list)) {
            // The API documentation reads the rules without a route: every field is optional there.
            return ['name' => ['sometimes', ...$name], 'ip' => ['sometimes', 'string', 'ip'], 'reason' => $this->reasonRules()];
        }

        return match ($this->playerList()) {
            MinecraftPlayerList::IpBans => ['ip' => ['required', 'string', 'ip'], 'reason' => $this->reasonRules()],
            MinecraftPlayerList::Bans => ['name' => ['required', ...$name], 'reason' => $this->reasonRules()],
            default => ['name' => ['required', ...$name]],
        };
    }
}
