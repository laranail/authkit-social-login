<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use LogicException;
use Illuminate\Http\Request;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Simtabi\Laranail\AuthKit\Social\Support\ProviderOptions;
use Simtabi\Laranail\AuthKit\Social\Services\ApiSignInAttempts;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialRedirectResult;
use Simtabi\Laranail\AuthKit\Social\Contracts\StatelessSocialRedirectInterface;

/**
 * Hands a client with no session the provider URL that begins sign-in, bound to that client.
 *
 * Lived in AbstractApiSocialController until 2026-12; moved here so the leg that starts an attempt
 * is reachable from somewhere other than one route, as the leg that finishes it already was.
 *
 * The driver is not made stateless. It runs as it does for a browser, against a session of its own
 * that ApiSignInAttempts keeps for this attempt, so it generates and checks its own `state` and, where
 * enabled, PKCE. See ApiSignInAttempts for the attacks that closes.
 *
 * It works on a copy of the driver Socialite caches, given a blank request: this leg reads no input,
 * so it needs nothing from the framework's request, and the scopes, PKCE and session it sets stay on
 * the copy instead of on a driver the rest of the process shares. Once the binding is issued the copy
 * is detached (ApiSignInAttempts::detach()), so the attempt's session is not left on it either.
 */
class StatelessSocialRedirect implements StatelessSocialRedirectInterface
{
    public function __construct(
        private readonly SocialiteFactory $socialite,
        private readonly ApiSignInAttempts $attempts,
    ) {}

    public function execute(SocialIdentityProviderInterface $provider, string $guard): StatelessSocialRedirectResult
    {
        $driver = clone $this->socialite->driver($provider->driver());

        if (! ApiSignInAttempts::required()) {
            if (method_exists($driver, 'stateless')) {
                $driver = $driver->stateless();
            }

            // The same scopes and parameters the browser leg sends, `hd` and `prompt` included.
            // Applied after stateless() in case a custom driver's stateless() returns another object.
            ProviderOptions::apply($driver, $provider->slug());

            return new StatelessSocialRedirectResult(
                url: $driver->redirect()->getTargetUrl(),
            );
        }

        ProviderOptions::apply($driver, $provider->slug());

        $session = $this->attempts->attach(driver: $driver, request: new Request);

        try {
            $pkce = $this->attempts->usesPkce($provider->slug()) && is_callable([$driver, 'enablePKCE']);

            if ($pkce) {
                $driver->enablePKCE();
            }

            $url = $driver->redirect()->getTargetUrl();

            $state = $this->stateIn($url);

            // Read from the URL rather than the driver's session: the URL is what the provider sees and
            // echoes back, whatever the driver calls the value internally.
            if ($state === null) {
                throw new LogicException(sprintf(
                    'laranail/authkit-social-login cannot bind a session-less [%s] sign-in: its driver put no '
                    . '`state` in the authorization URL. A driver made stateless() elsewhere does this. Set '
                    . 'api.binding.required to false only if you accept losing the API\'s CSRF protection.',
                    $provider->slug(),
                ));
            }

            return new StatelessSocialRedirectResult(
                url: $url,
                state: $state,
                binding: $this->attempts->issue(
                    state: $state,
                    provider: $provider->slug(),
                    guard: $guard,
                    session: $session->all(),
                    pkce: $pkce,
                ),
            );
        } finally {
            // The attempt's session now lives in the cache. Nothing on the driver is needed again.
            $this->attempts->detach(driver: $driver);
        }
    }

    private function stateIn(string $url): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $state = $query['state'] ?? null;

        return is_string($state) && $state !== '' ? $state : null;
    }
}
