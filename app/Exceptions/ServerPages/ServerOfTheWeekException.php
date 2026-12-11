<?php

declare(strict_types=1);

namespace Pterodactyl\Exceptions\ServerPages;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A server of the week an administrator cannot pick. The message is shown as is.
 */
final class ServerOfTheWeekException extends HttpException
{
    public const string NOT_LISTED_MESSAGE = 'Only a server whose public page is listed on the discovery page can be the server of the week: published, listed by its owner, not hidden, and its server installed and not suspended.';

    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($status, $message);
    }

    /** The page is not published, not listed, hidden, or its server is suspended or not installed. */
    public static function notListed(): self
    {
        return new self(self::NOT_LISTED_MESSAGE);
    }
}
