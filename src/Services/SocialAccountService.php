<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Services;

use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Support\SocialConfig;
use Simtabi\Laranail\AuthKit\Contracts\SocialIdentityProviderInterface;

/**
 * Reads and removes the social accounts linked to a user.
 *
 * The rule that matters lives here rather than in a controller, because removing a credential is
 * the one social operation that can lock someone out permanently. An account created through social
 * sign-in has no password — `CreateNewUser` only ever runs for the local flow — so for such a user
 * the linked provider *is* the entire means of signing in. Unlinking it leaves an account nobody can
 * reach, including support.
 */
class SocialAccountService
{
    public function __construct(
        private \Illuminate\Contracts\Events\Dispatcher $events,
        private \Simtabi\Laranail\AuthKit\Contracts\SecurityNoticesInterface $notices,
        private \Simtabi\Laranail\AuthKit\Contracts\ChosenPasswordsInterface $chosenPasswords,
    ) {}

    /**
     * Every provider currently linked to a user.
     *
     * @return Collection<int, Social>
     */
    public function forUser(Authenticatable $user): Collection
    {
        return Social::query()
            ->where('socialable_type', $user::class)
            ->where('socialable_id', $user->getAuthIdentifier())
            ->orderBy('provider')
            ->get();
    }

    /**
     * Whether removing this provider would leave the user able to sign in.
     *
     * Exposed separately from unlink() so a UI can disable the control and explain why, rather than
     * offering an action that then refuses.
     */
    public function canUnlink(Authenticatable $user, SocialIdentityProviderInterface $provider): bool
    {
        $remaining = $this->forUser($user)
            ->reject(fn (Social $social): bool => $this->slugOf($social) === $provider->slug())
            ->count();

        if ($remaining > 0) {
            return true;
        }

        // The last provider may go only if the holder can still sign in with a password they chose.
        // AuthKit answers that per account, from laranail/password's state. A provider-created account holds a
        // random password nobody knows, so the password column alone cannot.
        $chosen = $this->chosenPasswords->chosen($user);

        if ($chosen !== null) {
            return $chosen;
        }

        // Nothing records it for this account. Fall back to the old global switch, deprecated: it trusted any
        // non-empty password, including the random one provisioning wrote. Remove in 1.0.
        return (bool) SocialConfig::get('unlink.trust_password_column', false)
            && $this->hasPassword($user);
    }

    /**
     * Remove a linked provider, or return false when doing so would lock the user out.
     *
     * Returns false rather than throwing because the caller has to render something either way, and
     * "you cannot remove your only way to sign in" is an ordinary answer to give a user, not an
     * exceptional one.
     */
    public function unlink(Authenticatable $user, SocialIdentityProviderInterface $provider): bool
    {
        // The check and the delete are one transaction behind a lock on the account, so two unlinks
        // racing for the last two providers cannot each see the other one still there.
        $connection = $user instanceof Model ? $user->getConnection() : (new Social())->getConnection();

        $deleted = $connection->transaction(function () use ($user, $provider): ?int {
            if ($user instanceof Model) {
                $user->newQueryWithoutScopes()->whereKey($user->getKey())->lockForUpdate()->first();
            }

            $linked = Social::query()
                ->where('socialable_type', $user::class)
                ->where('socialable_id', $user->getAuthIdentifier());
            $linked->clone()->lockForUpdate()->get();

            if (! $this->canUnlink(user: $user, provider: $provider)) {
                return null;
            }

            return $linked->where('provider', $provider->slug())->delete();
        });

        if ($deleted === null) {
            return false;
        }

        if ($deleted > 0) {
            $this->events->dispatch(new \Simtabi\Laranail\AuthKit\Social\Events\IdentityUnlinked($user::class, (string) $user->getAuthIdentifier(), $provider->slug()));
            $this->notices->send($user, \Simtabi\Laranail\AuthKit\Enums\SecurityChange::IDENTITY_UNLINKED);
        }

        return true;
    }

    /**
     * The stored provider slug, whether the model handed back an enum or a string.
     *
     * Social casts `provider` to SocialProvider, so a comparison against a slug string is silently
     * always false -- which made every "is this the last link" check answer no. A provider
     * contributed through the registry has no enum case at all, so the value comes back as a plain
     * string; both shapes have to be handled here.
     */
    private function slugOf(Social $social): string
    {
        $provider = $social->getAttribute('provider');

        return $provider instanceof SocialIdentityProviderInterface
            ? $provider->slug()
            : (string) $provider;
    }

    /**
     * Whether the password column holds anything at all.
     *
     * Consulted only when an application has opted in, because on its own it does not answer the
     * question that matters: a social-provisioned account carries a random hash and would pass this
     * check while being unable to sign in with a password.
     */
    private function hasPassword(Authenticatable $user): bool
    {
        if (! $user instanceof Model) {
            return false;
        }

        $password = $user->getAttribute('password');

        return is_string($password) && $password !== '';
    }
}
