<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialRedirectResult;
use Simtabi\Laranail\AuthKit\Social\Contracts\StatelessSocialRedirectInterface;

/**
 * Hands a client with no session the provider URL that begins sign-in.
 *
 * Lived in AbstractApiSocialController until 2026-12; moved here so the leg that starts an attempt
 * is reachable from somewhere other than one route, as the leg that finishes it already was.
 */
class StatelessSocialRedirect implements StatelessSocialRedirectInterface
{
    public function __construct(
        private readonly SocialiteFactory $socialite,
    ) {}

    public function execute(SocialIdentityProviderInterface $provider): StatelessSocialRedirectResult
    {
        $driver = $this->socialite->driver($provider->driver());

        if (method_exists($driver, 'stateless')) {
            $driver = $driver->stateless();
        }

        return new StatelessSocialRedirectResult(
            url: $driver->redirect()->getTargetUrl(),
        );
    }
}
