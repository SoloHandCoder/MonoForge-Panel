<?php

declare(strict_types=1);

namespace Pterodactyl\Exceptions\Http;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * A request to a panel feature an administrator switched off. It answers 404, like a page that
 * does not exist, with the code `FeatureDisabledException` so the SPA can say why.
 */
class FeatureDisabledException extends NotFoundHttpException
{
    public const string MESSAGE = 'This feature is turned off.';

    public function __construct(public readonly string $feature = '', ?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, $previous);
    }
}
