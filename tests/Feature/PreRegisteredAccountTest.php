<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;
use Workbench\App\Models\VerifyingUser;
use Simtabi\Laranail\AuthKit\Models\Passkey;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Actions\ResetUserPassword;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Actions\ResolveSocialIdentity;

// Someone registers in another person's address, never verifies it, and links their own GitHub
// account. When the address's owner signs in with a provider that verified the address, or resets
// the password, the account is theirs, and nothing the registrant left on it may survive.

trait PreRegisteredEnvironment
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', VerifyingUser::class);
    }
}

uses(PreRegisteredEnvironment::class);

function preRegistered(bool $verified = false): VerifyingUser
{
    expect(TestCredentials::password('squatter'))->not->toBe(TestCredentials::password('owner'));

    $user = VerifyingUser::query()->create([
        'name'     => 'Ama Mensah',
        'email'    => 'ama@example.com',
        'password' => TestCredentials::password('squatter'),
    ]);

    if ($verified) {
        $user->forceFill(['email_verified_at' => now()])->save();
    }

    // The registrant's own GitHub account, linked before verification was required to link.
    Social::query()->create([
        'socialable_type' => $user::class,
        'socialable_id'   => $user->getKey(),
        'provider'        => 'github',
        'provider_id'     => 'squatter-github',
        'email'           => 'squatter@example.net',
    ]);

    Passkey::withoutEvents(fn () => $user->passkeys()->create([
        'name'          => 'Planted key',
        'credential_id' => 'planted-' . $user->getKey(),
        'credential'    => [],
    ]));

    return $user;
}

function ownersGoogleIdentity(): SocialiteUser
{
    $raw = [
        'id'             => 'owner-google',
        'name'           => 'Ama Mensah',
        'email'          => 'ama@example.com',
        'email_verified' => true,
    ];

    $identity = new SocialiteUser;
    $identity->setRaw($raw);
    $identity->map($raw);
    $identity->token = 'owner-token';

    return $identity;
}

it('claims an unverified account its address owner signs in to with a provider', function (): void {
    $user = preRegistered();

    $signedIn = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(ownersGoogleIdentity()), 'web');

    $fresh = $user->fresh();
    expect($signedIn?->getAuthIdentifier())->toBe($user->getKey())
        ->and(Social::query()->pluck('provider_id')->all())->toBe(['owner-google'])
        ->and($fresh->passkeys()->count())->toBe(0)
        ->and($fresh->email_verified_at)->not->toBeNull()
        ->and(Hash::check(TestCredentials::password('squatter'), $fresh->password))->toBeFalse();
});

it('links a provider to a verified account without removing anything', function (): void {
    $user = preRegistered(verified: true);

    app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(ownersGoogleIdentity()), 'web');

    expect(Social::query()->orderBy('provider_id')->pluck('provider_id')->all())->toBe(['owner-google', 'squatter-github'])
        ->and($user->fresh()->passkeys()->count())->toBe(1);
});

it('removes linked identities when a password reset claims the account', function (): void {
    $user = preRegistered();

    app(ResetUserPassword::class)->reset($user, [
        'password'              => TestCredentials::password('owner'),
        'password_confirmation' => TestCredentials::password('owner'),
    ]);

    expect(Social::query()->count())->toBe(0);
});

it('refuses an implicit link to a signed-in account whose address is unverified', function (): void {
    config(['laranail.authkit-social-login.linking.implicit_on_callback' => true]);
    $user = preRegistered();
    Social::query()->delete();
    $this->actingAs($user);

    $result = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(ownersGoogleIdentity()), 'web');

    expect($result)->toBeNull()
        ->and(Social::query()->count())->toBe(0);
});
