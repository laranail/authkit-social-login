<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Contracts\Container\Container;

/**
 * Runs the mount's CSRF middleware on a request that has a session.
 *
 * Forgery rides on the session cookie, so a request with a session is checked. A mount for token
 * clients starts none, and Laravel's CSRF middleware reads the session unconditionally, which
 * answered those clients with a 500.
 */
final readonly class VerifyCsrfWhenSessionExists
{
    public function __construct(private Container $container) {}

    /** @param class-string $csrf */
    public function handle(Request $request, Closure $next, string $csrf): mixed
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        return $this->container->make($csrf)->handle($request, $next);
    }
}
