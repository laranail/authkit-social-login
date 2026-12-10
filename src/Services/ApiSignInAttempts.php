<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Services;

use LogicException;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Simtabi\Laranail\AuthKit\Social\Support\SocialConfig;

/**
 * Carries a session-less sign-in attempt from its first leg to its second, and only for the client
 * that started it.
 *
 * ## Why this exists
 *
 * A browser sign-in is protected by Socialite's `state`, kept in the cookie session: the callback is
 * refused unless the `state` the provider echoes matches the one this browser was sent off with. An
 * API client has no cookie session, so that check was switched off with `stateless()` and nothing
 * replaced it. The callback then exchanged any `code` it was handed, which left two attacks open
 * (RFC 9700 sections 2.1 and 4.7):
 *
 *  - **Login CSRF.** An attacker completes sign-in at the provider as themselves and gets the
 *    victim's client to submit that code. The victim is signed into the attacker's account.
 *  - **Replay of a leaked code.** A code read off a log or an intercepted redirect is redeemed by
 *    whoever holds it.
 *
 * ## What it does instead
 *
 * The attempt gets the session Socialite expects, kept here in the cache rather than in a cookie,
 * and the client gets the only key to it:
 *
 *  - The first leg lets the provider's own driver run exactly as it does in a browser -- it puts its
 *    `state` in the URL and keeps it, with any PKCE verifier and, for Apple, its nonce, in a session
 *    -- and records that session here under the `state`, with the provider and guard it was started
 *    for. The client is handed a random **binding**, of which only a SHA-256 hash is kept.
 *  - The second leg must present the `state` that came back with the code and the binding. Both are
 *    compared in constant time, and the attempt is spent before the code is exchanged. The session is
 *    then handed back to the driver, so Socialite's own state check, PKCE exchange and Apple's nonce
 *    check all run unchanged.
 *
 * An attacker's code arrives with the attacker's `state`, which is bound to the attacker's binding,
 * so the victim's client cannot complete it. A leaked code with its `state` is useless without the
 * binding, which never travels through the provider. Where the provider checks PKCE, the verifier
 * also ties the code to this attempt, so a code injected beside some other attempt's `state` fails
 * at the provider.
 *
 * `api.binding.required` turns this off, restoring the old `stateless()` exchange. That reopens both
 * attacks, and is only there for a client that cannot be updated in step with the server.
 */
final class ApiSignInAttempts
{
    /** The longest an attempt may live, whatever is configured. A provider's code lives about as long. */
    public const int MAX_TTL_SECONDS = 600;

    /** Vendor-scoped: the cache is shared with the application and every other package. */
    private const string PREFIX = 'laranail.authkit-social-login.api-sign-in.';

    public function __construct(
        private readonly CacheFactory $caches,
    ) {}

    /** Whether the binding is required. On unless the application turns it off. */
    public static function required(): bool
    {
        // `true` when absent: an application that published its config before the key existed has an
        // `api` block without it, and Laravel's config merge is shallow, so the shipped default is lost.
        return (bool) SocialConfig::get('api.binding.required', true);
    }

    /** Whether the provider is asked for PKCE on this flow. */
    public function usesPkce(string $provider): bool
    {
        $providers = SocialConfig::get('api.pkce', ['google', 'github', 'x']);

        return is_array($providers) && in_array($provider, $providers, true);
    }

    /**
     * Give the driver a session of its own for this attempt, holding `$attributes`.
     *
     * The driver reads its input from a copy of `$request`, so the `code` and `state` it carries are
     * the ones the driver checks; StatelessSocialCallback passes one holding exactly the callback's
     * input. The copy is the driver's alone: `$request` itself has no session, and gains none.
     *
     * @param object $driver what Socialite's factory returned for the provider
     * @param array<mixed> $attributes
     */
    public function attach(object $driver, Request $request, array $attributes = []): Store
    {
        if (! is_callable([$driver, 'setRequest'])) {
            throw new LogicException(sprintf(
                'laranail/authkit-social-login cannot bind a session-less sign-in to a %s driver, which has '
                . 'no setRequest(). Bind it with a driver extending Socialite\'s AbstractProvider, or set '
                . 'api.binding.required to false -- which removes the API\'s CSRF protection.',
                $driver::class,
            ));
        }

        $session = new Store('laranail-authkit-social-login-api', new ArraySessionHandler(1));
        $session->put($attributes);

        $flow = $request->duplicate();
        $flow->setLaravelSession($session);
        $driver->setRequest($flow);

        return $session;
    }

    /**
     * End an attempt's hold on the driver, once the leg that needed it is over.
     *
     * The driver is pointed at `$request`, or at a blank request with no session and no input, so the
     * attempt's session -- its `state`, any PKCE verifier, Apple's nonce -- and the callback's `code`
     * are no longer reachable from it. Both StatelessSocialRedirect and StatelessSocialCallback call
     * this in a `finally`, on the copy of the driver they work on.
     *
     * A copy alone is not enough. Socialite caches one driver per provider for the whole process, and
     * cloning it is shallow: a driver that keeps its request in an object the copy shares with the
     * cached one -- a decorator around another provider, say -- would otherwise leave the last
     * attempt's session and code on that shared object, for the next request in the same worker.
     *
     * @param object $driver what Socialite's factory returned for the provider
     * @param Request|null $request the request to give the driver; null gives it a blank one
     */
    public function detach(object $driver, ?Request $request = null): void
    {
        if (is_callable([$driver, 'setRequest'])) {
            $driver->setRequest($request ?? new Request);
        }
    }

    /**
     * Record the attempt and return its binding: the only copy, of which a hash is kept.
     *
     * @param array<mixed> $session what the driver kept to finish this attempt
     */
    public function issue(string $state, string $provider, string $guard, array $session, bool $pkce): string
    {
        $binding = bin2hex(random_bytes(32));

        $this->cache()->put(
            key: $this->key($state),
            value: [
                'provider' => $provider,
                'guard'    => $guard,
                'binding'  => hash('sha256', $binding),
                'pkce'     => $pkce,
                'session'  => $session,
            ],
            ttl: $this->ttl(),
        );

        return $binding;
    }

    /**
     * Spend the attempt the `state` names, if the binding proves the caller started it.
     *
     * Refused -- null -- when nothing was recorded under the state, it has expired or been spent, or
     * the binding, provider or guard does not match. A refusal spends nothing: a `state` is visible
     * to anyone who sees the redirect, and a wrong guess must not cancel the real client's attempt.
     * The binding is 256 random bits, so guessing it is not an attack.
     *
     * The check and the spend happen under a lock where the store offers one, so two simultaneous
     * callbacks cannot both complete. Where it does not, both racers would need the binding, and the
     * provider redeems a code once.
     *
     * @return array{session: array<mixed>, pkce: bool}|null
     */
    public function spend(string $state, string $binding, string $provider, string $guard): ?array
    {
        if ($state === '' || $binding === '') {
            return null;
        }

        $cache = $this->cache();
        $key = $this->key($state);
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            return $this->take(cache: $cache, key: $key, binding: $binding, provider: $provider, guard: $guard);
        }

        // Not block(): a second callback for the same attempt arriving mid-spend is refused, not queued.
        $lock = $store->lock($key . ':spend', 10);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->take(cache: $cache, key: $key, binding: $binding, provider: $provider, guard: $guard);
        } finally {
            $lock->release();
        }
    }

    /** @return array{session: array<mixed>, pkce: bool}|null */
    private function take(Repository $cache, string $key, string $binding, string $provider, string $guard): ?array
    {
        $record = $cache->get($key);

        if (! is_array($record)
            || ! is_string($record['binding'] ?? null)
            || ! hash_equals($record['binding'], hash('sha256', $binding))
            || ($record['provider'] ?? null) !== $provider
            || ($record['guard'] ?? null) !== $guard) {
            return null;
        }

        $cache->forget($key);

        return [
            'session' => is_array($record['session'] ?? null) ? $record['session'] : [],
            'pkce'    => ($record['pkce'] ?? false) === true,
        ];
    }

    private function cache(): Repository
    {
        $store = SocialConfig::get('api.binding.store');

        return $this->caches->store(is_string($store) && $store !== '' ? $store : null);
    }

    /** The state is hashed into the key so its length and characters never reach the store. */
    private function key(string $state): string
    {
        return self::PREFIX . hash('sha256', $state);
    }

    private function ttl(): int
    {
        $ttl = (int) SocialConfig::get('api.binding.ttl', self::MAX_TTL_SECONDS);

        return $ttl > 0 ? min($ttl, self::MAX_TTL_SECONDS) : self::MAX_TTL_SECONDS;
    }
}
