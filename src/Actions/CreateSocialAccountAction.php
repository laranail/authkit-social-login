<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\CreateSocialAccountActionInterface;

class CreateSocialAccountAction implements CreateSocialAccountActionInterface
{
    public function __construct(
        private \Illuminate\Contracts\Events\Dispatcher $events,
    ) {}

    /**
     * @param ExternalIdentity|SocialiteUser $identity a Socialite user is deprecated since 0.4 and still converted
     */
    public function execute(Authenticatable $authenticatable, SocialIdentityProviderInterface $provider, ExternalIdentity|SocialiteUser $identity): Social
    {
        $identity = ExternalIdentity::fromLegacyInput($identity, self::class . '::execute()');

        $social = Social::create([
            'socialable_type' => get_class($authenticatable),
            'socialable_id'   => $authenticatable->getAuthIdentifier(),
            'provider'        => $provider,
            'provider_id'     => $identity->id,
            'name'            => $identity->name,
            'nickname'        => $identity->nickname,
            'email'           => $identity->email,
            'avatar_url'      => $identity->avatarUrl,
            'token'           => $identity->token,
            'refresh_token'   => $identity->refreshToken,
            'expires_at'      => $identity->expiresIn
                ? now()->addSeconds($identity->expiresIn)
                : null,
        ]);

        $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\IdentityLinked($authenticatable::class, (string) $authenticatable->getAuthIdentifier(), $provider->slug(), (string) $social->getKey()));

        return $social;
    }
}
