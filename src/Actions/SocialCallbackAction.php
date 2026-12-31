<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use Illuminate\Http\Request;
use InvalidArgumentException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Socialite\Two\InvalidStateException;
use Simtabi\Laranail\AuthKit\Support\AuthResult;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Simtabi\Laranail\AuthKit\Social\Support\ProviderOptions;
use Simtabi\Laranail\AuthKit\Social\Support\WebPkce;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Support\ResolvesIdentityProvider;
use Simtabi\Laranail\AuthKit\Social\Contracts\SocialCallbackActionInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SocialProviderUnavailableException;

class SocialCallbackAction implements SocialCallbackActionInterface
{
    use ResolvesIdentityProvider;

    public function __construct(
        private SocialiteFactory $socialite,
        private ResolveSocialIdentityInterface $resolver,
        private \Simtabi\Laranail\AuthKit\Contracts\IdentityProviderRegistryInterface $providers,
        private \Illuminate\Contracts\Events\Dispatcher $events,
    ) {}

    public function execute(Request $request, string $guard): AuthResult
    {
        $provider = $this->resolveProvider(request: $request);

        if ($request->filled('error')) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'web'));

            return AuthResult::failed();
        }
        $driver = $this->socialite->driver($provider->driver());
        ProviderOptions::apply($driver, $provider->slug());
        WebPkce::apply($driver, $provider->slug(), $request);

        try {
            $socialiteUser = $driver->user();
        } catch (ConnectException|ServerException $exception) {
            throw new SocialProviderUnavailableException($provider->slug(), $exception);
        } catch (InvalidStateException|ClientException) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'web'));

            return AuthResult::failed();
        }

        // A driver that names no one has signed no one in. ExternalIdentity is never built without
        // the provider's identifier, so the rule lives there and this only answers the refusal.
        try {
            $identity = ExternalIdentity::fromSocialite($socialiteUser);
        } catch (InvalidArgumentException) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'web'));

            return AuthResult::failed();
        }

        $user = $this->resolver->execute(
            provider: $provider,
            identity: $identity,
            guard: $guard,
        );

        if (! $user instanceof Authenticatable) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationFailed($provider->slug(), $guard, 'web'));

            return AuthResult::failed();
        }

        $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\SocialAuthenticationSucceeded($user::class, (string) $user->getAuthIdentifier(), $provider->slug(), $guard, 'web'));

        return AuthResult::passed($user);
    }
}
