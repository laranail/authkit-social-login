<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;

// Somebody registers in another person's address and never proves it. A model without
// MustVerifyEmail cannot be claimed, so the owner's provider sign-in must not land on that account.

function signInOnSquattedAddress(): mixed
{
    return app(ResolveSocialIdentityInterface::class)->execute(
        SocialProvider::GOOGLE,
        new ExternalIdentity(id: 'owner-google', email: 'owner@example.com', claims: ['email_verified' => true]),
        'web',
    );
}

it('does not link by address to an account recorded as unverified', function (): void {
    User::factory()->create(['email' => 'owner@example.com', 'email_verified_at' => null]);

    expect(new User())->not->toBeInstanceOf(MustVerifyEmail::class)
        ->and(signInOnSquattedAddress())->toBeNull()
        ->and(Social::query()->count())->toBe(0);
});

it('links as before when the application says its unverified accounts are trusted', function (): void {
    config()->set('laranail.authkit-social-login.linking.trust_unverified_accounts', true);
    User::factory()->create(['email' => 'owner@example.com', 'email_verified_at' => null]);

    expect(signInOnSquattedAddress())->not->toBeNull()
        ->and(Social::query()->count())->toBe(1);
});
