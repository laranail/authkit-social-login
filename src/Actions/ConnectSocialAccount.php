<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use LogicException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Two\InvalidStateException;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Support\WebPkce;
use Simtabi\Laranail\AuthKit\Enums\IdentityLinkFailure;
use Simtabi\Laranail\AuthKit\Support\EmailVerification;
use Simtabi\Laranail\AuthKit\Social\Support\HostedDomain;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Simtabi\Laranail\AuthKit\Social\Support\ProviderOptions;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Simtabi\Laranail\AuthKit\Exceptions\IdentityLinkException;
use Simtabi\Laranail\AuthKit\Contracts\AccountLockoutInterface;
use Simtabi\Laranail\AuthKit\Contracts\IdentityLinkingInterface;
use Simtabi\Laranail\AuthKit\Social\Support\SocialConnectResult;
use Simtabi\Laranail\AuthKit\Social\Support\ResolvesIdentityProvider;
use Simtabi\Laranail\AuthKit\Social\Contracts\ConnectSocialAccountInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\CreateSocialAccountActionInterface;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SocialProviderUnavailableException;

/**
 * Connecting a provider to the account you are already signed into.
 *
 * Every decision about whether the link is allowed belongs to AuthKit's
 * `IdentityLinkingInterface`; this owns the OAuth round trip and the row. That split is the point:
 * the rules live in one place that cannot sign anyone in and cannot see an email address, and this
 * class cannot quietly grow its own version of them.
 */
class ConnectSocialAccount implements ConnectSocialAccountInterface
{
    use ResolvesIdentityProvider;

    /** Where the web flow parks the token across the redirect. Vendor-scoped: the session is shared. */
    public const string SESSION_KEY = 'laranail.authkit-social-login.connect_token';

    /** The input a token-authenticated client hands the token back on. */
    public const string TOKEN_INPUT = 'link_token';

    public function __construct(
        private SocialiteFactory $socialite,
        private IdentityLinkingInterface $linking,
        private CreateSocialAccountActionInterface $createSocialAccount,
        private \Simtabi\Laranail\AuthKit\Contracts\IdentityProviderRegistryInterface $providers,
        private \Simtabi\Laranail\AuthKit\Contracts\SecurityNoticesInterface $notices,
        private AccountLockoutInterface $lockout,
        private Repository $config,
    ) {}

    public function start(Request $request, Authenticatable $user, string $guard, string $callbackUrl): SocialConnectResult
    {
        $provider = $this->resolveProvider(request: $request);

        // A password in the query string is never a credential this endpoint accepts. Drop it
        // before linking reads request input so only the POST body (or a fresh session
        // confirmation) can satisfy the recent-auth rule; a query value cannot be replayed from
        // URLs, proxy logs, history or referrers.
        $request->query->remove('password');

        // Read before linking, which stamps a new confirmation when it accepts a password. Only a
        // start that has no confirmation to ride on has its password checked.
        $passwordSupplied = $this->bodyPassword($request) !== '';
        $passwordWillBeChecked = $passwordSupplied && ! $this->sessionConfirmed($request);

        // Checked before issueIntent so a locked account is refused even if its session is fresh,
        // and a refusal is never charged as another password failure.
        $this->lockout->assertUnlocked($user, $guard);

        try {
            // Issued before the redirect, so a refusal -- no recent credential -- happens here
            // rather than after the user has been round the provider and back.
            $token = $this->linking->issueIntent(
                request: $request,
                user: $user,
                guard: $guard,
                provider: $provider->slug(),
            );
        } catch (IdentityLinkException $exception) {
            // Only a wrong password is a failed reauthentication attempt. An unverified address
            // refuses before the password is checked, and a missing credential is not a guess.
            // AuthKit's own linking service counts it itself, so only a replacement is counted here.
            if (! $this->linking instanceof \Simtabi\Laranail\AuthKit\Services\IdentityLinking
                && $passwordSupplied
                && $exception->failure === IdentityLinkFailure::RecentAuthenticationRequired
                && ! EmailVerification::pending($user)) {
                $retryAfter = $this->lockout->recordFailure($user, $guard);

                if ($retryAfter > 0) {
                    throw $this->lockout->lockedException($retryAfter);
                }
            }

            throw $exception;
        }

        // Clearing the count without a password proof would let a confirmed session wipe the failures
        // of somebody guessing the same account's password elsewhere.
        if ($passwordWillBeChecked) {
            $this->lockout->recordSuccess($user, $guard);
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $token);
        }

        $driver = $this->configure($this->socialite->driver($provider->driver()), $provider->slug(), $callbackUrl);
        WebPkce::apply($driver, $provider->slug(), $request);

        return new SocialConnectResult(
            url: $driver->redirect()->getTargetUrl(),
            token: $token,
        );
    }

    public function complete(Request $request, Authenticatable $user, string $guard, string $callbackUrl, bool $stateless = false): Social
    {
        $provider = $this->resolveProvider(request: $request);

        /*
         * Spend the intent before talking to the provider.
         *
         * The other order reads as friendlier -- a provider error would not burn the attempt --
         * but it means a replayed callback URL causes a token exchange against the provider every
         * time before anything refuses it. Refusing first costs the user one restart in the rare
         * case the provider errors, and costs an attacker the whole replay.
         */
        $this->linking->consumeIntent(
            request: $request,
            token: $this->token($request),
            user: $user,
            guard: $guard,
            provider: $provider->slug(),
        );

        $driver = $this->configure($this->socialite->driver($provider->driver()), $provider->slug(), $callbackUrl);

        if ($stateless && method_exists($driver, 'stateless')) {
            $driver = $driver->stateless();
        } else {
            WebPkce::apply($driver, $provider->slug(), $request);
        }

        try {
            $socialUser = $driver->user();
        } catch (ConnectException|ServerException $exception) {
            throw new SocialProviderUnavailableException($provider->slug(), $exception);
        } catch (InvalidStateException|ClientException) {
            throw ValidationException::withMessages(['provider' => __('laranail/authkit-social-login::messages.authentication_failed')]);
        }

        // A driver that names no one has signed no one in. ExternalIdentity is never built without
        // the provider's identifier, so the rule lives there and this only answers the refusal.
        try {
            $identity = ExternalIdentity::fromSocialite($socialUser);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['provider' => __('laranail/authkit-social-login::messages.authentication_failed')]);
        }

        if (! HostedDomain::admits($provider, $identity)) {
            throw ValidationException::withMessages(['provider' => __('laranail/authkit-social-login::messages.authentication_failed')]);
        }

        $existing = Social::query()
            ->where('provider', $provider->slug())
            ->where('provider_id', $identity->id)
            ->first();

        // The owner lookup lives here because this package owns the table; the rule about what
        // that owner means lives in AuthKit. An identity held by somebody else is refused, and
        // one already held by this user returns unchanged rather than duplicating a row.
        $this->linking->assertLinkable($user, $existing?->socialable);

        if ($existing !== null) {
            return $existing;
        }

        $social = $this->createSocialAccount->execute(
            authenticatable: $user,
            provider: $provider,
            identity: $identity,
        );

        $this->notices->send($user, \Simtabi\Laranail\AuthKit\Enums\SecurityChange::IDENTITY_LINKED);

        return $social;
    }

    /**
     * The password from the request payload, never from the query string.
     *
     * Form posts carry it in Symfony's request bag; JSON clients in the JSON bag. Reading only
     * those is what keeps a `?password=` credential out of the recent-auth check. A value that is
     * not a string is dropped: linking casts what it finds, so a JSON number would be checked as a
     * password without ever being counted here.
     */
    private function bodyPassword(Request $request): string
    {
        $source = $request->isJson() ? $request->json() : $request->request;
        $password = $source->all()['password'] ?? '';

        if (! is_string($password)) {
            $source->remove('password');

            return '';
        }

        return $password;
    }

    /** The same freshness rule linking applies to Laravel's own `password.confirm` stamp. */
    private function sessionConfirmed(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        return $confirmedAt > 0 && (time() - $confirmedAt) < (int) $this->config->get('auth.password_timeout', 10800);
    }

    /**
     * The token the attempt is being finished with: the session for a browser, the request for a
     * client that has none. Never both -- a session value is not read from input.
     */
    private function token(Request $request): string
    {
        if ($request->hasSession()) {
            return (string) $request->session()->pull(self::SESSION_KEY, '');
        }

        return (string) $request->input(self::TOKEN_INPUT, '');
    }

    /**
     * Apply the provider's configured scopes and parameters, and pin the redirect URI.
     *
     * The connect callback is a different endpoint from the sign-in callback, so the driver's
     * configured `redirect` is wrong for this flow. It has to be set on both legs: the provider
     * records it on the authorize call and checks it again on the token exchange.
     *
     * @param SocialiteProvider $driver what `SocialiteFactory::driver()` returns
     *
     * @return SocialiteProvider
     */
    private function configure(mixed $driver, string $slug, string $callbackUrl): mixed
    {
        if (method_exists($driver, 'redirectUrl')) {
            $driver = $driver->redirectUrl($callbackUrl);
        }

        // Socialite's redirectUrl() is fluent and returns the driver itself, so this holds for every
        // driver it ships. Saying so is what lets the calls below, and the caller's, be checked
        // against the provider contract rather than against whatever the call happened to return.
        if (! $driver instanceof SocialiteProvider) {
            throw new LogicException(sprintf(
                'laranail/authkit-social-login expected the [%s] Socialite driver to remain a %s after '
                . 'redirectUrl(); it returned %s.',
                $slug,
                SocialiteProvider::class,
                get_debug_type($driver),
            ));
        }

        ProviderOptions::apply($driver, $slug);

        return $driver;
    }
}
