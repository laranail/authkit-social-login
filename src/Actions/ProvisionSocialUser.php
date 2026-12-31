<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Support\UserModelResolver;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Contracts\ChosenPasswordsInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\ProvisionSocialUserInterface;

/**
 * The default provisioning: the user model of the guard's provider, with the provider's name and
 * verified address, and a random password nobody knows. The account has no password of its own
 * until its holder chooses one; AuthKit records which it is, when laranail/password is installed.
 */
class ProvisionSocialUser implements ProvisionSocialUserInterface
{
    public function __construct(
        private Hasher $hasher,
        private ChosenPasswordsInterface $chosenPasswords,
    ) {}

    /**
     * @param ExternalIdentity|SocialiteUser $identity a Socialite user is deprecated since 0.4 and still converted
     */
    public function create(ExternalIdentity|SocialiteUser $identity, string $email, string $guard): Authenticatable
    {
        $identity = ExternalIdentity::fromLegacyInput($identity, self::class . '::create()');
        $userModel = UserModelResolver::resolve(guard: $guard);

        /** @var Model&Authenticatable $user */
        $user = new $userModel;
        $user->forceFill([
            'name'              => $identity->name ?? $identity->nickname ?? '',
            'email'             => $email,
            'email_verified_at' => now(),
            'password'          => $this->hasher->make(Str::random(32)),
        ]);
        $user->save();
        // Recorded as generated, so the account is known to have no password its holder can type.
        $this->chosenPasswords->forget($user);

        return $user;
    }
}
