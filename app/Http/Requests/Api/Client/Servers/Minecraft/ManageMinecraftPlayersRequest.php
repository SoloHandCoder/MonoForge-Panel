<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Minecraft;

use Pterodactyl\Contracts\Http\ClientPermissionsRequest;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Services\Games\Minecraft\MinecraftPlayerList;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Changing the whitelist, the operators or the bans, or kicking a player, needs
 * `players.manage`. Names and addresses end up in console commands, so the requests that take
 * them check them strictly: a Minecraft name, an IP address, and a reason without line breaks.
 * Removing takes the name or address from the URL (the controller checks it).
 */
class ManageMinecraftPlayersRequest extends ClientApiRequest implements ClientPermissionsRequest
{
    /** A ban or kick reason: one line, no control characters. */
    public const string REASON_PATTERN = '/^[^\p{Cc}]*$/u';

    public function permission(): string
    {
        return Permissions::PlayersManage->value;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'A Minecraft name has 1 to 16 letters, digits and underscores.',
            'reason.regex' => 'The reason must be one line of text.',
        ];
    }

    public function playerList(): MinecraftPlayerList
    {
        $list = $this->route('list');

        return (is_string($list) ? MinecraftPlayerList::tryFrom($list) : null) ?? throw new NotFoundHttpException('That player list does not exist.');
    }

    public function reason(): ?string
    {
        $reason = $this->input('reason');

        return is_string($reason) ? $reason : null;
    }

    /**
     * @return ValidationRuleSet
     */
    protected function reasonRules(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:100', 'regex:'.self::REASON_PATTERN];
    }
}
