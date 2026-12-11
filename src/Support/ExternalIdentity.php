<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

use SensitiveParameter;
use InvalidArgumentException;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * The person an identity provider says signed in, in a shape that does not depend on the protocol
 * that carried them.
 *
 * The lookup that finds, links or creates the account (ResolveSocialIdentityInterface), the link
 * itself (CreateSocialAccountActionInterface) and the account a first sign-in creates
 * (ProvisionSocialUserInterface) all take one of these. An OAuth sign-in through Socialite becomes one
 * with fromSocialite(). An OIDC claim set or a SAML assertion becomes one through whatever received
 * it, without pretending to be a Socialite user.
 *
 * `id` is the provider's own identifier for the person, and is never blank: an existing link is found
 * by it. `claims` is what the provider sent about the person. The provider's hasVerifiedEmail() reads
 * it, so whether `email` is trusted stays the provider's decision, not this object's. The OAuth tokens
 * are null where the protocol has none, as SAML does, and are kept out of stack traces.
 *
 * It lives in this package because this package's lookup is its only reader. A sibling package that
 * needs it without social login is the fact that would move it to AuthKit.
 */
final readonly class ExternalIdentity
{
    /**
     * @param array<array-key, mixed> $claims
     */
    public function __construct(
        public string $id,
        public ?string $email = null,
        public ?string $name = null,
        public ?string $nickname = null,
        public ?string $avatarUrl = null,
        #[SensitiveParameter]
        public ?string $token = null,
        #[SensitiveParameter]
        public ?string $refreshToken = null,
        public ?int $expiresIn = null,
        public array $claims = [],
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('An external identity needs the provider\'s identifier for the person.');
        }
    }

    /**
     * The identity a Socialite driver returned.
     *
     * A blank text value becomes null, so an empty address is no address. A token or lifetime the
     * protocol does not have, as with OAuth 1, is null rather than an undefined property.
     *
     * @throws InvalidArgumentException when the driver gave no usable identifier
     */
    public static function fromSocialite(SocialiteUser $user): self
    {
        $id = $user->getId();

        if (! is_string($id) && ! is_int($id)) {
            throw new InvalidArgumentException('The provider returned no identifier for the person.');
        }

        $raw = $user instanceof AbstractUser ? $user->getRaw() : [];
        $expiresIn = $user->expiresIn ?? null;

        return new self(
            id: (string) $id,
            email: self::text($user->getEmail()),
            name: self::text($user->getName()),
            nickname: self::text($user->getNickname()),
            avatarUrl: self::text($user->getAvatar()),
            token: self::text($user->token ?? null),
            refreshToken: self::text($user->refreshToken ?? null),
            expiresIn: is_numeric($expiresIn) ? (int) $expiresIn : null,
            claims: is_array($raw) ? $raw : [],
        );
    }

    /**
     * The identity a default implementation was given, accepting the Socialite user these seams took
     * until 0.4.
     *
     * @internal
     *
     * @deprecated Since 0.4. Passing a Socialite user is still converted, with an E_USER_DEPRECATED
     *             notice naming the caller; it can stop being accepted in 0.5.
     */
    public static function fromLegacyInput(self|SocialiteUser $identity, string $method): self
    {
        if ($identity instanceof self) {
            return $identity;
        }

        trigger_error(
            "laranail/authkit-social-login: passing a Socialite user to {$method} is deprecated. "
            . 'Pass ' . self::class . '::fromSocialite($user) instead; a Socialite user will stop being accepted in 0.5.',
            E_USER_DEPRECATED,
        );

        return self::fromSocialite($identity);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
