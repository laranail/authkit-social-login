<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;

/**
 * Finds, links or creates the account an identity provider's sign-in belongs to.
 *
 * It takes an ExternalIdentity, not a Socialite user, so an OIDC claim set or a SAML assertion can
 * travel through the same rules as an OAuth sign-in. Until 0.4 it took a Socialite user; see
 * docs/upgrading.md.
 */
interface ResolveSocialIdentityInterface
{
    public function execute(SocialIdentityProviderInterface $provider, ExternalIdentity $identity, string $guard): ?Authenticatable;
}
