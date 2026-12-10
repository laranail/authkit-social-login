<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use Illuminate\Support\Str;
use Laravel\Socialite\AbstractUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Enums\SecurityChange;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Enums\AccountClaimProof;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Support\EmailVerification;
use Simtabi\Laranail\AuthKit\Support\UserModelResolver;
use Simtabi\Laranail\AuthKit\Social\Support\SocialConfig;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\CreateSocialAccountActionInterface;

class ResolveSocialIdentity implements ResolveSocialIdentityInterface
{
    public function __construct(
        private CreateSocialAccountActionInterface $createSocialAccount,
        // @deprecated: unused since provisioning moved to ProvisionSocialUser, which hashes the random
        // password itself. Kept so positional construction still works; removed in 1.0.
        \Illuminate\Contracts\Hashing\Hasher $hasher,
        private \Illuminate\Contracts\Auth\Factory $auth,
        private \Simtabi\Laranail\AuthKit\Contracts\ClaimAccountInterface $claims,
        private \Simtabi\Laranail\AuthKit\Contracts\SecurityNoticesInterface $notices,
        private \Simtabi\Laranail\AuthKit\Contracts\RegistrationPolicyInterface $registration,
        private \Simtabi\Laranail\AuthKit\Social\Contracts\ProvisionSocialUserInterface $provisioner,
        private \Illuminate\Contracts\Events\Dispatcher $events,
    ) {}

    public function execute(SocialIdentityProviderInterface $provider, SocialiteUser $socialUser, string $guard): ?Authenticatable
    {
        $social = Social::query()
            ->where('provider', $provider->slug())
            ->where('provider_id', $socialUser->getId())
            ->first();

        // Read the signed-in user through the guard this callback is for. `$this->auth->user()`
        // answers for the default guard, which on an application using any other one is null --
        // and a null here would read as "nobody is signed in", which is exactly the branch the
        // check below exists to avoid taking.
        $current = $this->auth->guard($guard)->user();

        if ($social !== null) {
            $owner = $social->socialable;

            // Returning the owner signs them in, so it is only ever right when nobody is signed
            // in already. Someone finishing this flow while authenticated as a different account
            // is refused: the identity is not transferred, and the session is not switched to its
            // owner. Without this, completing a provider callback with somebody else's identity
            // replaced the current session with theirs.
            if ($current !== null && ! $this->isSameAccount($current, $owner)) {
                return null;
            }

            $social->update([
                'token'         => $socialUser->token,
                'refresh_token' => $socialUser->refreshToken,
                'expires_at'    => $socialUser->expiresIn
                    ? now()->addSeconds($socialUser->expiresIn)
                    : null,
            ]);

            return $owner;
        }

        $userModel = UserModelResolver::resolve(guard: $guard);

        if ($current !== null) {
            // Being signed in is not consent to add a sign-in method. Deliberate connecting is
            // AuthKit's IdentityLinkingInterface, which asks for a recently confirmed credential
            // and a single-use attempt bound to the user who began it.
            if (! SocialConfig::get('linking.implicit_on_callback', false)) {
                return null;
            }

            // Nor may an account whose address is unproven gain one, implicitly or otherwise: the
            // registrant need not be the address's owner. AuthKit refuses the deliberate flow for
            // the same reason.
            if (EmailVerification::pending($current)) {
                return null;
            }

            $this->createSocialAccount->execute(
                authenticatable: $current,
                provider: $provider,
                socialUser: $socialUser,
            );

            $this->notices->send($current, SecurityChange::IDENTITY_LINKED);

            return $current;
        }

        $email = $this->normalizedVerifiedEmail($provider, $socialUser);

        if ($email !== null && ($existingUser = $this->findUserByEmail($userModel, $email)) !== null) {
            // The provider has just proved the address, which the account never did. Whoever
            // registered it need not be the person signing in now, so the account is claimed first:
            // the registrant's password, passkeys, second factor, sessions and linked providers all
            // go, as a password reset would remove them. A verified account is not touched.
            if ($existingUser instanceof Model) {
                $this->claims->execute($existingUser, AccountClaimProof::IdentityProvider);
            }

            $this->createSocialAccount->execute(
                authenticatable: $existingUser,
                provider: $provider,
                socialUser: $socialUser,
            );

            $this->notices->send($existingUser, SecurityChange::IDENTITY_LINKED);

            return $existingUser;
        }

        if ($email === null || $this->findUserByEmail($userModel, $email) !== null) {
            return null;
        }

        // A provider sign-up is registration, so it asks the same policy as the password form:
        // registration switched off no longer leaves this way in open. A refusal fails like any
        // other, so the answer does not tell the caller that no account holds this address.
        if (! $this->registration->allows(\Simtabi\Laranail\AuthKit\Enums\RegistrationPath::Provider, $email)) {
            return null;
        }

        $user = $this->provisioner->create($socialUser, $email, $guard);

        $this->createSocialAccount->execute(
            authenticatable: $user,
            provider: $provider,
            socialUser: $socialUser,
        );

        // A provider sign-up is a registration, so it says so as the password form does: welcome,
        // onboarding and audit listeners stop skipping it. Laravel's own email-verification listener
        // sends nothing here, because the provider's address arrives verified.
        $this->events->dispatch(new \Illuminate\Auth\Events\Registered($user));
        $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Events\UserRegistered($user::class, (string) $user->getAuthIdentifier()));

        return $user;
    }

    private function normalizedVerifiedEmail(SocialIdentityProviderInterface $provider, SocialiteUser $socialUser): ?string
    {
        $email = $socialUser->getEmail();

        if ($email === null || ! $this->emailIsVerified($provider, $socialUser)) {
            return null;
        }

        return Str::lower($email);
    }

    private function emailIsVerified(SocialIdentityProviderInterface $provider, SocialiteUser $socialUser): bool
    {
        // hasVerifiedEmail() is the whole question: a provider that asserts nothing answers
        // false there whatever the payload claims, whether it is a built-in enum case or one
        // contributed by a sub-package.
        $rawUser = $socialUser instanceof AbstractUser
            ? $socialUser->getRaw()
            : [];

        return is_array($rawUser) && $provider->hasVerifiedEmail($rawUser);
    }

    /**
     * Same account, compared on both the model class and the key.
     *
     * The key alone is not enough: `socialable` is a morph, so id 1 of one model and id 1 of
     * another are different accounts that would otherwise compare equal.
     */
    private function isSameAccount(Authenticatable $user, ?Authenticatable $other): bool
    {
        return $other !== null
            && $user::class === $other::class
            && hash_equals((string) $user->getAuthIdentifier(), (string) $other->getAuthIdentifier());
    }

    private function findUserByEmail(string $userModel, ?string $email): ?Authenticatable
    {
        if ($email === null) {
            return null;
        }

        return $userModel::query()->where('email', $email)->first();
    }
}
