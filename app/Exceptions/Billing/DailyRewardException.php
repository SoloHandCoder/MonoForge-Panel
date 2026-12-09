<?php

declare(strict_types=1);

namespace Pterodactyl\Exceptions\Billing;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A daily reward that cannot be claimed. Its message is shown to the player as is: 409 when
 * today's reward was already claimed, 422 when the account cannot claim one.
 */
class DailyRewardException extends HttpException
{
    public const string ALREADY_CLAIMED = "You already claimed today's reward. Come back tomorrow.";

    public const string SHARED_TODAY = "Today's reward was already claimed from your network or with your linked Discord or Google account.";

    public static function alreadyClaimed(): self
    {
        return new self(409, self::ALREADY_CLAIMED);
    }

    public static function sharedToday(): self
    {
        return new self(409, self::SHARED_TODAY);
    }

    public static function notEligible(string $reason): self
    {
        return new self(422, $reason);
    }
}
