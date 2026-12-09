<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Pterodactyl\Exceptions\Http\FeatureDisabledException;
use Pterodactyl\Services\Features\Features;
use Symfony\Component\HttpFoundation\Response;

/**
 * `feature:<key>[,<key>...]`: the route exists only while every named feature is on. Otherwise
 * it answers 404 "This feature is turned off." (JSON for API requests, the not-found page for
 * pages), for sessions and API keys alike.
 */
final readonly class EnsureFeatureIsEnabled
{
    public function __construct(private Features $features) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        foreach ($keys as $key) {
            throw_unless($this->features->enabled($key), FeatureDisabledException::class, $key);
        }

        return $next($request);
    }
}
