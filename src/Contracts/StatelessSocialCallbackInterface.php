<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Contracts;

use Simtabi\Laranail\AuthKit\Support\TokenResult;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialCallbackInput;

interface StatelessSocialCallbackInterface
{
    /**
     * Complete a social sign-in for a client with no session and return an API token.
     *
     * Takes an authorization code, not an access token from the client: only the code flow lets this
     * package verify that the credential was issued to *this* application. See
     * StatelessSocialCallback for why the token-exchange shape is deliberately not offered.
     *
     * `$input` carries the code with the `state` and `binding` StatelessSocialRedirect issued; the
     * implementation reads nothing from the framework request. Build it with
     * StatelessSocialCallbackInput::fromRequest() in a controller, or construct it directly.
     *
     * Returns null when the attempt is refused or the identity resolves to no user -- a missing or
     * spent binding, an unverified or missing email, or an existing account the provider cannot prove
     * ownership of.
     *
     * @throws \Simtabi\Laranail\AuthKit\Social\Exceptions\SecondFactorRequired when the account has
     *                                                                          a second factor enrolled;
     *                                                                          no token is issued
     */
    public function execute(
        SocialIdentityProviderInterface $provider,
        string $guard,
        StatelessSocialCallbackInput $input,
        ?string $tokenName = null,
    ): ?TokenResult;
}
