<?php

declare(strict_types=1);

namespace Pterodactyl\Exceptions\Games;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A Players page action that cannot be done, in words the player should see: a name no
 * Minecraft account has, a player already on a list, a server that is starting, Mojang not
 * answering. The message is shown as is.
 */
class MinecraftPlayerException extends HttpException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($status, $message);
    }
}
