<?php

declare(strict_types=1);

namespace Pterodactyl\Exceptions\Worlds;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A world download or upload failed in a way the user should see: a server that is not
 * Minecraft or Terraria, a world that does not exist, a .zip that is not a world, another
 * transfer that is running. The message is shown as is.
 */
class WorldTransferException extends HttpException
{
    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($status, $message);
    }
}
