<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

use Illuminate\Support\Str;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;

/**
 * Holds Google's Workspace restriction on the way back.
 *
 * `google.with.hd` is sent to Google, where it only preselects an account: the person can pick another,
 * or open the URL without it. The `hd` claim Google returns is what says which Workspace domain an
 * account belongs to, so that claim has to match. `*` means any Workspace account.
 */
final class HostedDomain
{
    public static function admits(SocialIdentityProviderInterface $provider, ExternalIdentity $identity): bool
    {
        if ($provider->slug() !== SocialProvider::GOOGLE->value) {
            return true;
        }

        $required = SocialConfig::get('google.with.hd');

        if (! is_string($required) || $required === '') {
            return true;
        }

        $claim = $identity->claims['hd'] ?? null;

        if (! is_string($claim) || $claim === '') {
            return false;
        }

        return $required === '*' || Str::lower($claim) === Str::lower($required);
    }
}
