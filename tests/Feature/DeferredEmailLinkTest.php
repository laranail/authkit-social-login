<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Workbench\App\Models\VerifyingUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Contracts\AccountStatusInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;

// A link made by address is a new way into the account. It is not written while the sign-in that
// would make it cannot complete.

function signInByAddress(): ?Authenticatable
{
    return app(ResolveSocialIdentityInterface::class)->execute(
        SocialProvider::GOOGLE,
        new ExternalIdentity(id: 'deferred-google', email: 'deferred@example.com', claims: ['email_verified' => true]),
        'web',
    );
}

it('writes no link while a second factor is still owed', function (): void {
    $user = User::factory()->create(['email' => 'deferred@example.com']);
    $user->forceFill([
        'two_factor_method'       => 'totp',
        'two_factor_secret'       => Crypt::encryptString(TestCredentials::secret('factor')),
        'two_factor_confirmed_at' => now(),
    ])->save();

    expect(signInByAddress()?->getAuthIdentifier())->toBe($user->getKey())
        ->and(Social::query()->count())->toBe(0);
});

it('writes no link to, and claims nothing of, a disabled account', function (): void {
    config()->set('auth.providers.users.model', VerifyingUser::class);
    $user = VerifyingUser::query()->create(['name' => 'Off', 'email' => 'deferred@example.com', 'password' => bcrypt(TestCredentials::password())]);
    $this->app->instance(AccountStatusInterface::class, new class implements AccountStatusInterface
    {
        public function canSignIn(Authenticatable $user): bool
        {
            return false;
        }
    });

    signInByAddress();

    expect(Social::query()->count())->toBe(0)
        ->and($user->fresh()->email_verified_at)->toBeNull();
});

it('still links by address when the sign-in can complete', function (): void {
    User::factory()->create(['email' => 'deferred@example.com']);

    expect(signInByAddress())->not->toBeNull()
        ->and(Social::query()->count())->toBe(1);
});
