<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Actions;

use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\UserProvider;
use Simtabi\Laranail\AuthKit\Support\AuthKit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Simtabi\Laranail\AuthKit\Enums\SecurityChange;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Enums\AccountClaimProof;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Support\EmailVerification;
use Simtabi\Laranail\AuthKit\Support\UserModelResolver;
use Simtabi\Laranail\AuthKit\Social\Support\HostedDomain;
use Simtabi\Laranail\AuthKit\Social\Support\SocialConfig;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\CreateSocialAccountActionInterface;

class ResolveSocialIdentity implements ResolveSocialIdentityInterface
{
    public function __construct(
        private CreateSocialAccountActionInterface $createSocialAccount,
        private \Illuminate\Contracts\Auth\Factory $auth,
        private \Simtabi\Laranail\AuthKit\Contracts\ClaimAccountInterface $claims,
        private \Simtabi\Laranail\AuthKit\Contracts\SecurityNoticesInterface $notices,
        private \Simtabi\Laranail\AuthKit\Contracts\RegistrationPolicyInterface $registration,
        private \Simtabi\Laranail\AuthKit\Social\Contracts\ProvisionSocialUserInterface $provisioner,
        private \Illuminate\Contracts\Events\Dispatcher $events,
        private \Simtabi\Laranail\AuthKit\Contracts\AccountStatusInterface $accounts,
        private \Simtabi\Laranail\AuthKit\Contracts\TwoFactorAuthenticationInterface $twoFactor,
    ) {}

    /**
     * @param ExternalIdentity|SocialiteUser $identity a Socialite user is deprecated since 0.4 and still converted
     */
    public function execute(SocialIdentityProviderInterface $provider, ExternalIdentity|SocialiteUser $identity, string $guard): ?Authenticatable
    {
        $identity = ExternalIdentity::fromLegacyInput($identity, self::class . '::execute()');

        // Before anything is read or written, for a first sign-in and every later one.
        if (! HostedDomain::admits($provider, $identity)) {
            return null;
        }

        $social = Social::query()
            ->where('provider', $provider->slug())
            ->where('provider_id', $identity->id)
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

            // The link may be to an account of another guard's model. A session guard keeps only the
            // key, so signing that account in here would load whoever holds the same key in this
            // guard's own table.
            if ($owner !== null && ! $this->belongsToGuard($owner, $guard)) {
                return null;
            }

            $social->update([
                'token'         => $identity->token,
                'refresh_token' => $identity->refreshToken,
                'expires_at'    => $identity->expiresIn
                    ? now()->addSeconds($identity->expiresIn)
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
                identity: $identity,
            );

            $this->notices->send($current, SecurityChange::IDENTITY_LINKED);

            return $current;
        }

        $email = $this->normalizedVerifiedEmail($provider, $identity);

        if ($email !== null && ($existingUser = $this->findUserByEmail($userModel, $email)) !== null) {
            // The application may want a provider added only by someone already signed in.
            if (! SocialConfig::get('linking.by_verified_email', true)) {
                return null;
            }

            // The database decides what "equal" means, and an accent-insensitive collation finds an
            // account at another mailbox. The provider vouched for this address only.
            if ($existingUser instanceof Model && Str::lower((string) $existingUser->getAttribute('email')) !== $email) {
                return null;
            }

            // `laranail.authkit.user_model` names one model for every guard, so the account found may
            // not be one this guard can sign in.
            if (! $this->belongsToGuard($existingUser, $guard)) {
                return null;
            }

            // A model without MustVerifyEmail cannot be claimed, so an address it records as never
            // proved may be held by somebody else, password and all. No link is made to it.
            if ($this->recordedUnverified($existingUser) && ! SocialConfig::get('linking.trust_unverified_accounts', false)) {
                return null;
            }

            // A disabled account is handed back for the sign-in to refuse, and nothing is written to it.
            if (! $this->accounts->canSignIn($existingUser)) {
                return $existingUser;
            }

            // The provider has just proved the address, which the account never did. Whoever
            // registered it need not be the person signing in now, so the account is claimed first:
            // the registrant's password, passkeys, second factor, sessions and linked providers all
            // go, as a password reset would remove them. A verified account is not touched.
            if ($existingUser instanceof Model) {
                $this->claims->execute($existingUser, AccountClaimProof::IdentityProvider);
            }

            // With a second factor still owed, the sign-in has proved one factor only, so no link is
            // written: the challenge is answered in authkit, which has nowhere to finish one. The
            // address matches again next time, and the holder can connect the provider once signed in.
            // Asked after the claim, which removes a registrant's factor.
            if ($this->twoFactor->enabled($existingUser)) {
                return $existingUser;
            }

            $this->createSocialAccount->execute(
                authenticatable: $existingUser,
                provider: $provider,
                identity: $identity,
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

        // An additional sign-in area, such as /admin, takes no sign-ups unless its guard is opted in.
        if (! $this->mayRegisterOn($guard)) {
            return null;
        }

        // Checked before anything is written: an account this guard cannot load is never created.
        if (! $this->guardStores($userModel, $guard)) {
            return null;
        }

        $user = $this->provisioner->create($identity, $email, $guard);

        $this->createSocialAccount->execute(
            authenticatable: $user,
            provider: $provider,
            identity: $identity,
        );

        // A provider sign-up is a registration, so it says so as the password form does: welcome,
        // onboarding and audit listeners stop skipping it. Laravel's own email-verification listener
        // sends nothing here, because the provider's address arrives verified.
        $this->events->dispatch(new \Illuminate\Auth\Events\Registered($user));
        $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Events\UserRegistered($user::class, (string) $user->getAuthIdentifier()));

        return $user;
    }

    private function normalizedVerifiedEmail(SocialIdentityProviderInterface $provider, ExternalIdentity $identity): ?string
    {
        // hasVerifiedEmail() is the whole question: a provider that asserts nothing answers false
        // there whatever the claims say, whether it is a built-in enum case or one contributed by a
        // sub-package.
        if ($identity->email === null || ! $provider->hasVerifiedEmail($identity->claims)) {
            return null;
        }

        return Str::lower($identity->email);
    }

    /** An `email_verified_at` left empty on a model that has no MustVerifyEmail to claim through. */
    private function recordedUnverified(Authenticatable $user): bool
    {
        return $user instanceof Model
            && ! $user instanceof MustVerifyEmail
            && array_key_exists('email_verified_at', $user->getAttributes())
            && $user->getAttribute('email_verified_at') === null;
    }

    /**
     * The primary guard, or one opted in here or on its authkit-preset mount.
     */
    private function mayRegisterOn(string $guard): bool
    {
        if ($guard === AuthKit::guard()) {
            return true;
        }

        $optedIn = SocialConfig::get('registration.guards', []);

        return (is_array($optedIn) && in_array($guard, $optedIn, true))
            // @facade-call-exempt: Reads the preset's own mount switch at call time; the preset is optional.
            || config("laranail.authkit-preset.guards.{$guard}.registration") === true;
    }

    /**
     * Whether the guard's own provider loads this account by its key.
     *
     * The provider is asked, not the configured class name, so a guard whose model narrows a shared
     * table with a global scope refuses the rows outside it. A provider that returns something other
     * than a model, such as the database provider, is compared by class instead.
     */
    private function belongsToGuard(Authenticatable $account, string $guard): bool
    {
        $provider = $this->providerOf($guard);
        $loaded = $provider?->retrieveById($account->getAuthIdentifier());

        if ($loaded instanceof Model && $account instanceof Model) {
            return $loaded->getTable() === $account->getTable()
                && $loaded->getConnection()->getName() === $account->getConnection()->getName();
        }

        if ($provider !== null && $loaded === null) {
            return false;
        }

        return is_a($account, UserModelResolver::resolve(guard: $guard));
    }

    /** Whether an account of `$userModel` would be stored where this guard looks for accounts. */
    private function guardStores(string $userModel, string $guard): bool
    {
        $provider = $this->providerOf($guard);

        if (! $provider instanceof EloquentUserProvider) {
            return true;
        }

        $expected = $provider->createModel();
        $actual = new $userModel;

        return $actual instanceof Model
            && $expected->getTable() === $actual->getTable()
            && $expected->getConnection()->getName() === $actual->getConnection()->getName();
    }

    private function providerOf(string $guard): ?UserProvider
    {
        $auth = $this->auth->guard($guard);
        $provider = method_exists($auth, 'getProvider') ? $auth->getProvider() : null;

        return $provider instanceof UserProvider ? $provider : null;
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
