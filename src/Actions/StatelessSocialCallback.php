<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use LogicException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Socialite\Two\InvalidStateException;
use Simtabi\Laranail\AuthKit\Support\TokenResult;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Simtabi\Laranail\AuthKit\Social\Support\ProviderOptions;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Services\ApiSignInAttempts;
use Simtabi\Laranail\AuthKit\Contracts\IssueTokenForUserInterface;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SecondFactorRequired;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialCallbackInput;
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
 *  - Apple's identity token is a real JWT, and the community provider checks its audience and
 *    nonce from 6.1, this package's floor. Before that it constrained only issuer, signature and
 *    expiry (`IssuedBy`, `SignedWith`, `LooseValidAt`) and never added `PermittedFor`.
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
 *
 * ## Why the input is a parameter
 *
 * Until 0.2 this read `code`, `state` and `binding` from a Request injected into its constructor, so
 * it could only be driven by an HTTP request, and an instance shared across requests -- under Octane,
 * say -- would have read a stale one. It now takes them as a StatelessSocialCallbackInput and reads
 * nothing from the framework request. The provider's driver still reads its code and state from a
 * request of its own, so it is given one carrying those two values and the input's provider fields,
 * such as Apple's `user` object; never the binding. Like StatelessSocialRedirect, it works on a copy
 * of the driver Socialite caches for the process, so that request, the attempt's session, PKCE and
 * `stateless()` all stay with this attempt. Once the code is exchanged or refused the copy is detached
 * (ApiSignInAttempts::detach()), so neither the code nor the attempt's session stays on it.
 */
class StatelessSocialCallback implements StatelessSocialCallbackInterface
{
    public function __construct(
        private readonly SocialiteFactory $socialite,
        private readonly ResolveSocialIdentityInterface $resolver,
        private readonly IssueTokenForUserInterface $issuer,
        private \Illuminate\Contracts\Events\Dispatcher $events,
        private readonly ApiSignInAttempts $attempts,
        private readonly \Simtabi\Laranail\AuthKit\Contracts\TwoFactorAuthenticationInterface $twoFactor,
        private readonly \Simtabi\Laranail\AuthKit\Actions\StartTwoFactorChallenge $startChallenge,
    ) {}

    /**
     * `$input` holds the `code`, and the `state` and `binding` StatelessSocialRedirect handed out;
     * without the binding required, only the code is used.
     */
    public function execute(
        SocialIdentityProviderInterface $provider,
        string $guard,
        StatelessSocialCallbackInput $input,
        ?string $tokenName = null,
    ): ?TokenResult {
        $driver = clone $this->socialite->driver($provider->driver());
        $request = $this->driverRequest($input);

        if (ApiSignInAttempts::required()) {
            // Spent before the code is exchanged, so a replay is refused even if the exchange fails.
            $attempt = $input->state !== null && $input->binding !== null
                ? $this->attempts->spend(state: $input->state, binding: $input->binding, provider: $provider->slug(), guard: $guard)
                : null;

            if ($attempt === null) {
                $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

                return null;
            }

            $this->attempts->attach(driver: $driver, request: $request, attributes: $attempt['session']);

            if ($attempt['pkce'] && is_callable([$driver, 'enablePKCE'])) {
                $driver->enablePKCE();
            }
        } else {
            if (method_exists($driver, 'stateless')) {
                // Guard rather than assume: a custom driver that does not implement stateless() would
                // otherwise silently perform the session state check and fail for every API client.
                $driver = $driver->stateless();
            }

            $this->giveRequest(driver: $driver, request: $request, provider: $provider->slug());
        }

        // Applied to the resolved driver, after any stateless() that returned another object, and
        // before user() because some drivers read their scopes while building the identity.
        ProviderOptions::apply($driver, $provider->slug());

        try {
            $socialiteUser = $driver->user();
        } catch (ConnectException|ServerException $exception) {
            throw new SocialProviderUnavailableException($provider->slug(), $exception);
        } catch (InvalidStateException|ClientException) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

            return null;
        } finally {
            // The code has been exchanged or refused, so neither it nor the attempt's session is
            // needed on the driver again.
            $this->attempts->detach(driver: $driver);
        }

        // A driver that names no one has signed no one in. ExternalIdentity is never built without
        // the provider's identifier, so the rule lives there and this only answers the refusal.
        try {
            $identity = ExternalIdentity::fromSocialite($socialiteUser);
        } catch (InvalidArgumentException) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

            return null;
        }

        // The same resolver the web flow uses. Verification and account-linking rules are decided
        // in exactly one place, so an API client can never be granted something a browser could not.
        $user = $this->resolver->execute(
            provider: $provider,
            identity: $identity,
            guard: $guard,
        );

        if (! $user instanceof Authenticatable) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'api'));

            return null;
        }

        // The provider is a first factor, as a password is. An account with a second factor enrolled
        // stops at the same challenge a password sign-in does, and no token exists until it is
        // answered. Asked of the service alone, never of a config flag: enrolment is the authority,
        // as it is for `Api\LoginController`.
        if ($this->twoFactor->enabled($user)) {
            throw new SecondFactorRequired($this->startChallenge->execute($user, $guard));
        }

        $result = $this->issuer->execute(
            user: $user,
            name: $tokenName ?? 'api-social-' . $provider->slug(),
        );
        $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationSucceeded($user::class, (string) $user->getAuthIdentifier(), $provider->slug(), $guard, 'api'));

        return $result;
    }

    /**
     * What the driver reads: the provider's own fields, the code and, when there is one, the state.
     * Never the binding, which StatelessSocialCallbackInput refuses among the provider fields.
     */
    private function driverRequest(StatelessSocialCallbackInput $input): Request
    {
        $parameters = [...$input->providerFields, 'code' => $input->code];

        if ($input->state !== null) {
            $parameters['state'] = $input->state;
        }

        return Request::create(uri: '/', method: 'POST', parameters: $parameters);
    }

    /**
     * Give a driver the request holding this callback's input.
     *
     * Refused, rather than skipped, for a driver with no setRequest(): it would read the code from
     * the request it was built with, which is an input this action does not see. ApiSignInAttempts
     * refuses such a driver for the same reason while the binding is required.
     *
     * @param object $driver what Socialite's factory returned for the provider
     */
    private function giveRequest(object $driver, Request $request, string $provider): void
    {
        if (! is_callable([$driver, 'setRequest'])) {
            throw new LogicException(sprintf(
                'laranail/authkit-social-login cannot pass the [%s] callback\'s code to a %s driver, which has no '
                . 'setRequest(). Bind it with a driver extending Socialite\'s AbstractProvider.',
                $provider,
                $driver::class,
            ));
        }

        $driver->setRequest($request);
    }
}
