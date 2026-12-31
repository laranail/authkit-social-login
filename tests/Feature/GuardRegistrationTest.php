<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;

// An additional sign-in area, such as /admin, must not let a stranger create an account there by
// signing in with a provider.

beforeEach(function (): void {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
});

function signUpOn(string $guard): ?Illuminate\Contracts\Auth\Authenticatable
{
    return app(ResolveSocialIdentityInterface::class)->execute(
        SocialProvider::GOOGLE,
        new ExternalIdentity(id: 'new-google', email: 'new@example.com', claims: ['email_verified' => true]),
        $guard,
    );
}

it('creates no account on a guard other than the primary one', function (): void {
    expect(signUpOn('admin'))->toBeNull()
        ->and(User::query()->count())->toBe(0);
});

it('still creates an account on the primary guard', function (): void {
    expect(signUpOn('web'))->not->toBeNull();
});

it('creates an account on an additional guard that was opted in', function (string $key, mixed $value): void {
    config()->set($key, $value);

    expect(signUpOn('admin'))->not->toBeNull();
})->with([
    'in this package'     => ['laranail.authkit-social-login.registration.guards', ['admin']],
    'on the preset mount' => ['laranail.authkit-preset.guards.admin.registration', true],
]);

it('still signs an existing account in on an additional guard', function (): void {
    $user = User::factory()->create(['email' => 'new@example.com']);

    expect(signUpOn('admin')?->getAuthIdentifier())->toBe($user->getKey());
});
