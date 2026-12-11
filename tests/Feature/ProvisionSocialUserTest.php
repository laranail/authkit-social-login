<?php

declare(strict_types=1);

use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Workbench\App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Events\UserRegistered;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Actions\ResolveSocialIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ProvisionSocialUserInterface;

// A first provider sign-in registers an account. The application decides what that account holds,
// and its registration listeners hear about it as they do for the password form.

function arrivingIdentity(string $email = 'abena@example.com'): SocialiteUser
{
    $raw = ['id' => 'google-' . $email, 'name' => 'Abena Darko', 'email' => $email, 'email_verified' => true];

    $identity = new SocialiteUser;
    $identity->setRaw($raw);
    $identity->map($raw);
    $identity->token = TestCredentials::secret();

    return $identity;
}

it('announces a provider sign-up as a registration, once, after the link exists', function (): void {
    Event::fake([Registered::class, UserRegistered::class]);
    Notification::fake();

    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(arrivingIdentity()), 'web');

    expect($user)->not->toBeNull();
    Event::assertDispatchedTimes(Registered::class, 1);
    Event::assertDispatched(Registered::class, fn (Registered $event): bool => $event->user->getAuthIdentifier() === $user->getAuthIdentifier()
        && Social::query()->where('socialable_id', $user->getAuthIdentifier())->exists());
    Event::assertDispatched(UserRegistered::class, fn (UserRegistered $event): bool => $event->userId === (string) $user->getAuthIdentifier());

    // The provider's address arrives verified, so Laravel's verification listener has nothing to send.
    Notification::assertNothingSent();
});

it('announces nothing when an existing account signs in', function (): void {
    $existing = User::query()->create(['name' => 'Abena Darko', 'email' => 'abena@example.com', 'password' => TestCredentials::password()]);
    $existing->forceFill(['email_verified_at' => now()])->save();
    Event::fake([Registered::class, UserRegistered::class]);

    app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(arrivingIdentity()), 'web');

    Event::assertNotDispatched(Registered::class);
    Event::assertNotDispatched(UserRegistered::class);
});

it('creates the account through the application\'s own provisioner', function (): void {
    app()->bind(ProvisionSocialUserInterface::class, fn (): ProvisionSocialUserInterface => new class implements ProvisionSocialUserInterface
    {
        public function create(ExternalIdentity $identity, string $email, string $guard): Authenticatable
        {
            $user = new User;
            $user->forceFill(['name' => 'Member ' . $identity->id, 'email' => $email, 'email_verified_at' => now(), 'password' => TestCredentials::password()]);
            $user->save();

            return $user;
        }
    });

    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(arrivingIdentity()), 'web');

    expect($user?->getAttribute('name'))->toBe('Member google-abena@example.com')
        ->and(Social::query()->where('socialable_id', $user?->getAuthIdentifier())->exists())->toBeTrue();
});
