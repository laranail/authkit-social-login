<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;

/**
 * Records that an account signs in with a provider's identity. Until 0.4 it took a Socialite user.
 */
interface CreateSocialAccountActionInterface
{
    public function execute(Authenticatable $authenticatable, SocialIdentityProviderInterface $provider, ExternalIdentity $identity): Social;
}
