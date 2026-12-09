<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Contracts;

use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialRedirectResult;

interface StatelessSocialRedirectInterface
{
    /**
     * Begin a social sign-in for a client with no session: the URL the client should open.
     *
     * The first of the two legs StatelessSocialCallback completes.
     */
    public function execute(SocialIdentityProviderInterface $provider): StatelessSocialRedirectResult;
}
