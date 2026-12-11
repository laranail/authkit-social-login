<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;

/**
 * Creates the account a first provider sign-in registers.
 *
 * The default fills `name`, `email`, `email_verified_at` and a random password nobody knows. An
 * application whose users table needs more -- a username, a tenant, a role, a profile row -- binds
 * its own. It runs only after the registration policy allowed the sign-up and no account holds the
 * address, and the provider link and the registration events follow it, so a replacement creates
 * the account and nothing else.
 *
 * Until 0.4 it took a Socialite user; it now takes the ExternalIdentity the lookup was given.
 */
interface ProvisionSocialUserInterface
{
    /**
     * @param string $email the provider's verified address, already normalised
     * @param string $guard the guard the sign-in is for, whose provider names the user model
     */
    public function create(ExternalIdentity $identity, string $email, string $guard): Authenticatable;
}
