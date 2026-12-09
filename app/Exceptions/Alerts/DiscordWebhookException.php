<?php

declare(strict_types=1);

namespace Pterodactyl\Exceptions\Alerts;

use RuntimeException;

/**
 * A Discord webhook message that was not delivered. The message never holds the webhook URL
 * (its token is a secret), so the exception is safe to report and to show to the owner.
 */
final class DiscordWebhookException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $rejected = false)
    {
        parent::__construct($message);
    }

    /**
     * @param  bool  $rejected  Discord answered and refused it (a deleted webhook, a bad token), so
     *                          retrying will not help; otherwise Discord could not be reached
     */
    /** A saved webhook URL that is no longer accepted: the owner has to set it again. */
    public static function invalidUrl(): self
    {
        return new self('The Discord webhook URL is not valid any more. Set it again.', rejected: true);
    }
}
