<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;

// An identity links to one account of one model. A callback for another guard must not hand that
// account back: a session guard stores only the key, so user 1 signed in on the admin guard is
// loaded as administrator 1.

class GuardIsolationAdmin extends Authenticatable
{
    protected $table = 'guard_isolation_admins';

    protected $guarded = [];
}

beforeEach(function (): void {
    Schema::create('guard_isolation_admins', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });

    config()->set('auth.providers.admins', ['driver' => 'eloquent', 'model' => GuardIsolationAdmin::class]);
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'admins']);
});

function guardIsolationIdentity(string $email = 'person@example.com'): ExternalIdentity
{
    return new ExternalIdentity(id: 'person-google', email: $email, name: 'Person', claims: ['email_verified' => true]);
}

function resolveOn(string $guard, ?ExternalIdentity $identity = null): ?Illuminate\Contracts\Auth\Authenticatable
{
    return app(ResolveSocialIdentityInterface::class)->execute(SocialProvider::GOOGLE, $identity ?? guardIsolationIdentity(), $guard);
}

it('refuses on one guard an identity linked to an account of another', function (): void {
    $user = User::factory()->create(['email' => 'person@example.com']);
    Social::query()->create(['socialable_type' => $user::class, 'socialable_id' => $user->getKey(), 'provider' => 'google', 'provider_id' => 'person-google']);

    expect(resolveOn('admin'))->toBeNull()
        ->and(resolveOn('web')?->getAuthIdentifier())->toBe($user->getKey());
});

it('does not link or return an account of another guard by address', function (): void {
    User::factory()->create(['email' => 'person@example.com']);
    config()->set('laranail.authkit.user_model', User::class);

    expect(resolveOn('admin'))->toBeNull()
        ->and(Social::query()->count())->toBe(0);
});

it('does not provision an account of another guard', function (): void {
    // Opted in, so that only the guard's own store can refuse.
    config()->set('laranail.authkit-social-login.registration.guards', ['admin']);
    config()->set('laranail.authkit.user_model', User::class);

    expect(resolveOn('admin'))->toBeNull()
        ->and(User::query()->count())->toBe(0);
});

it('still signs an administrator in on the administrator guard', function (): void {
    $admin = GuardIsolationAdmin::query()->create(['name' => 'Admin', 'email' => 'person@example.com', 'password' => bcrypt(Simtabi\Laranail\Package\Tools\Testing\TestCredentials::password()), 'email_verified_at' => now()]);

    expect(resolveOn('admin'))->toBeInstanceOf(GuardIsolationAdmin::class)
        ->and(resolveOn('admin')?->getAuthIdentifier())->toBe($admin->getKey());
});
