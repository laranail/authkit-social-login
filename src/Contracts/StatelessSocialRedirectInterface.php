<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Contracts;

use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialRedirectResult;

interface StatelessSocialRedirectInterface
{
    /**
     * Begin a social sign-in for a client with no session.
     *
     * Returns the URL the client should open, and -- unless the application has turned the binding
     * off -- the `state` and `binding` StatelessSocialCallback requires back with the code. The
     * attempt is recorded for `$guard` and this provider only, and lives ten minutes at most.
     */
    public function execute(SocialIdentityProviderInterface $provider, string $guard): StatelessSocialRedirectResult;
}
