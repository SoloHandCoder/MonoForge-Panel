<?php

declare(strict_types=1);

namespace Pterodactyl\Exceptions\Billing;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A gift that cannot be sent, in words the sender should see. Nothing was changed.
 */
class TokenGiftException extends HttpException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($status, $message);
    }

    public static function refused(string $message): self
    {
        return new self($message);
    }
}
