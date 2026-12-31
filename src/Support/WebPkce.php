<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

use Closure;
use Illuminate\Http\Request;
use Laravel\Socialite\Two\AbstractProvider;

/**
 * Turns PKCE on for a browser leg, for the providers listed in `web.pkce`.
 *
 * The verifier lives in the browser's session, so a request without one is left alone. Every leg that
 * redirects and every leg that exchanges the code asks here, or the two would disagree.
 */
final class WebPkce
{
    public static function apply(object $driver, string $slug, Request $request): void
    {
        $providers = SocialConfig::get('web.pkce', ['google', 'github', 'x']);

        if (is_array($providers) && in_array($slug, $providers, true) && is_callable([$driver, 'enablePKCE'])
            && self::requestOf($driver, $request)->hasSession()) {
            $driver->enablePKCE();
        }
    }

    /**
     * The request the driver keeps the verifier on. It is the current one in an application; a
     * driver an application built with another request is judged by that one.
     */
    private static function requestOf(object $driver, Request $fallback): Request
    {
        if (! $driver instanceof AbstractProvider) {
            return $fallback;
        }

        $held = Closure::bind(fn (): mixed => get_object_vars($this)['request'] ?? null, $driver, AbstractProvider::class)();

        return $held instanceof Request ? $held : $fallback;
    }
}
