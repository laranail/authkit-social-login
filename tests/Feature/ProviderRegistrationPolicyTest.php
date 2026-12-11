<?php

declare(strict_types=1);

use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Workbench\App\Models\User;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Actions\ResolveSocialIdentity;

// A first sign-in with a provider creates an account, so it is registration and asks authkit's
// registration policy. Switching registration off used to leave this way in open.

function newcomersGoogleIdentity(string $email = 'efua@example.com'): SocialiteUser
{
    $raw = ['id' => 'google-' . $email, 'name' => 'Efua Owusu', 'email' => $email, 'email_verified' => true];

    $identity = new SocialiteUser;
    $identity->setRaw($raw);
    $identity->map($raw);
    $identity->token = 'newcomer-token';

    return $identity;
}

it('creates an account for a newcomer while registration is open, as before', function (): void {
    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(newcomersGoogleIdentity()), 'web');

    expect($user)->not->toBeNull()
        ->and(User::query()->where('email', 'efua@example.com')->exists())->toBeTrue();
});

it('creates no account once registration is closed, and writes nothing', function (): void {
    config(['laranail.authkit.registration.enabled' => false]);

    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(newcomersGoogleIdentity()), 'web');

    expect($user)->toBeNull()
        ->and(User::query()->count())->toBe(0)
        ->and(Social::query()->count())->toBe(0);
});

it('still signs an existing account in when only provider sign-up is closed', function (): void {
    config(['laranail.authkit.registration.providers' => false]);

    $existing = User::query()->create(['name' => 'Efua Owusu', 'email' => 'efua@example.com', 'password' => TestCredentials::password()]);
    $existing->forceFill(['email_verified_at' => now()])->save();

    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(newcomersGoogleIdentity()), 'web');

    expect($user?->getAuthIdentifier())->toBe($existing->getKey());

    expect(app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(newcomersGoogleIdentity('kojo@example.com')), 'web'))->toBeNull()
        ->and(User::query()->count())->toBe(1);
});

it('creates accounts with a provider only, the form being closed', function (): void {
    config(['laranail.authkit.registration.enabled' => false, 'laranail.authkit.registration.providers' => true]);

    expect(app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(newcomersGoogleIdentity()), 'web'))->not->toBeNull();
});
