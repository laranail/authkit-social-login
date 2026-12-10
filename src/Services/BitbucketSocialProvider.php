<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Services;

use SocialiteProviders\Manager\ConfigTrait;
use Laravel\Socialite\Two\BitbucketProvider;

/** Expose Socialite's confirmed-primary-email selection to AuthKit's identity resolver. */
class BitbucketSocialProvider extends BitbucketProvider
{
    use ConfigTrait;

    /** @param array<string, mixed> $user the provider's decoded JSON user payload */
    protected function mapUserToObject(array $user)
    {
        // With the `email` scope, Socialite replaces the address with the one /user/emails marks
        // `is_primary` and `is_confirmed` (or null when there is none, or the call fails). Without
        // that scope there is no address to trust.
        $user['email_verified'] = in_array('email', $this->scopes, true)
            && is_string($user['email'] ?? null)
            && filter_var($user['email'], FILTER_VALIDATE_EMAIL) !== false;

        return parent::mapUserToObject($user);
    }
}
