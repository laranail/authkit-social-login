<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use Illuminate\Http\Request;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Socialite\Two\InvalidStateException;
use Simtabi\Laranail\AuthKit\Support\TokenResult;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Simtabi\Laranail\AuthKit\Social\Services\ApiSignInAttempts;
use Simtabi\Laranail\AuthKit\Contracts\IssueTokenForUserInterface;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\StatelessSocialCallbackInterface;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SocialProviderUnavailableException;

/**
 * Completes a social sign-in for a client with no session, and returns an API token.
 *
 * ## Why this takes an authorization code and not an access token
 *
 * The obvious shape for native social login is "the app does the OAuth dance with the provider's
 * SDK, posts the resulting access token, and the server exchanges it for a user" via Socialite's
 * `userFromToken()`. That shape is **not offered here, deliberately**, because it cannot be made
 * safe with what the providers give us:
 *
 *  - `userFromToken()` calls the provider's userinfo endpoint with the token. The response carries
 *    the user's identity and **no `aud` claim**, so there is nothing in it to compare against our
 *    own client id.
 *  - A token is therefore accepted purely because the provider says it is valid — including a token
 *    minted for a *different* application by the same provider. Anyone able to obtain one for their
 *    own app can present it here and be signed in as that provider's user. This is the standard
 *    token-substitution attack on native social login.
 *  - Even Apple's identity token, which is a real JWT, is not audience-checked: the community
 *    provider constrains issuer, signature and expiry (`IssuedBy`, `SignedWith`, `LooseValidAt`)
 *    and never adds `PermittedFor`.
 *
 * The authorization-code flow has no such hole. **We** perform the exchange, with our own client id
 * and secret, against the provider's token endpoint. A code issued to a different application fails
 * that exchange, because the credentials do not match the code. The client never handles a token we
 * then have to trust.
 *
 * ## Why the code must come back with its `state` and binding
 *
 * The exchange proves the code was issued to this application. It does not prove it was issued to
 * *this client*: an attacker can complete sign-in at the provider as themselves and have a victim's
 * client post that code (login CSRF), or redeem a code that leaked from a log or a redirect. A
 * browser is protected from both by Socialite's session-bound `state`; an API client has no session,
 * and until 2026-12 this action called `stateless()`, which dropped that check and put nothing in its
 * place. ApiSignInAttempts now holds the attempt's session in the cache and gives the client a
 * binding for it, so the callback is refused unless the `state` and binding match an attempt this
 * client started, for this provider and guard, within ten minutes, once. Socialite's own state check,
 * and PKCE where enabled, then run on the exchange as they do in a browser.
 *
 * `api.binding.required` = false restores the `stateless()` exchange, and with it both attacks.
 */
class StatelessSocialCallback implements StatelessSocialCallbackInterface
{
    public function __construct(
        private readonly SocialiteFactory $socialite,
        private readonly ResolveSocialIdentityInterface $resolver,
        private readonly IssueTokenForUserInterface $issuer,
        private \Illuminate\Contracts\Events\Dispatcher $events,
        private readonly ApiSignInAttempts $attempts,
        private readonly Request $request,
    ) {}

    /**
     * Reads `code`, `state` and `binding` from the current request. `state` and `binding` are those
     * StatelessSocialRedirect handed out; without the binding required, only `code` is read.
     */
    public function execute(SocialIdentityProviderInterface $provider, string $guard, ?string $tokenName = null): ?TokenResult
    {
        $driver = $this->socialite->driver($provider->driver());
        $bound = ApiSignInAttempts::required();

        if ($bound) {
            $state = $this->request->input('state');
            $binding = $this->request->input('binding');

            // Spent before the code is exchanged, so a replay is refused even if the exchange fails.
            $attempt = is_string($state) && is_string($binding)
                ? $this->attempts->spend(state: $state, binding: $binding, provider: $provider->slug(), guard: $guard)
                : null;

            if ($attempt === null) {
                $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

                return null;
            }

            $this->attempts->attach(driver: $driver, request: $this->request, attributes: $attempt['session']);

            if ($attempt['pkce'] && is_callable([$driver, 'enablePKCE'])) {
                $driver->enablePKCE();
            }
        } elseif (method_exists($driver, 'stateless')) {
            // Guard rather than assume: a custom driver that does not implement stateless() would
            // otherwise silently perform the session state check and fail for every API client.
            $driver = $driver->stateless();
        }

        try {
            $socialiteUser = $driver->user();
        } catch (ConnectException|ServerException $exception) {
            throw new SocialProviderUnavailableException($provider->slug(), $exception);
        } catch (InvalidStateException|ClientException) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

            return null;
        } finally {
            if ($bound) {
                $this->attempts->detach(driver: $driver, request: $this->request);
            }
        }

        $providerId = $socialiteUser->getId();

        if ((! is_string($providerId) && ! is_int($providerId)) || trim((string) $providerId) === '') {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

            return null;
        }

        // The same resolver the web flow uses. Verification and account-linking rules are decided
        // in exactly one place, so an API client can never be granted something a browser could not.
        $user = $this->resolver->execute(
            provider: $provider,
            socialUser: $socialiteUser,
            guard: $guard,
        );

        if (! $user instanceof Authenticatable) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

            return null;
        }

        $result = $this->issuer->execute(
            user: $user,
            name: $tokenName ?? 'api-social-' . $provider->slug(),
        );
        $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationSucceeded($user::class, (string) $user->getAuthIdentifier(), $provider->slug(), $guard, 'api'));

        return $result;
    }
}
