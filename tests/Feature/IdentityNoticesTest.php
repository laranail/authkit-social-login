<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Store;
use Workbench\App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Enums\SecurityChange;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Actions\ConnectSocialAccount;
use Simtabi\Laranail\AuthKit\Notifications\AccountSecurityChanged;
use Simtabi\Laranail\AuthKit\Social\Actions\ResolveSocialIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\UnlinkSocialAccountInterface;

// A provider that can sign in to an account is a way into it, so adding or removing one is told to
// the account the way a new passkey is -- except when it is how the account was created, where
// there is nobody yet to warn.

beforeEach(fn () => Notification::fake());

function noticeIdentity(string $id = 'notice-google', string $email = 'kofi@example.com'): SocialiteUser
{
    $raw = ['id' => $id, 'name' => 'Kofi Boateng', 'email' => $email, 'email_verified' => true];

    $identity = new SocialiteUser;
    $identity->setRaw($raw);
    $identity->map($raw);
    $identity->token = 'notice-token';

    return $identity;
}

function noticeRequest(Store $session, string $leg): Request
{
    $method = $leg === 'connect' ? 'POST' : 'GET';
    $request = Request::create(uri: "/auth/social/google/{$leg}", method: $method);
    $request->setRouteResolver(fn () => (new Route($method, "/auth/social/{provider}/{$leg}", []))->bind($request));
    $request->route()->setParameter('provider', 'google');
    $request->setLaravelSession($session);

    return $request;
}

function expectNotice(User $user, SecurityChange $change): void
{
    Notification::assertSentTo($user, AccountSecurityChanged::class, fn (AccountSecurityChanged $notice): bool => $notice->change === $change);
}

it('tells the account when a provider is connected to it', function (): void {
    Socialite::fake('google', noticeIdentity());
    $user = User::factory()->create();
    $session = new Store('authkit_notice_test', new ArraySessionHandler(120), Str::random(40));
    $session->start();
    $session->put('auth.password_confirmed_at', time());
    $callback = 'https://app.test/auth/social/google/connect/callback';

    app(ConnectSocialAccount::class)->start(noticeRequest($session, 'connect'), $user, 'web', $callback);
    app(ConnectSocialAccount::class)->complete(noticeRequest($session, 'connect/callback'), $user, 'web', $callback);

    expectNotice($user, SecurityChange::IDENTITY_LINKED);
});

it('tells an existing account when a provider is linked to it by its address', function (): void {
    $user = User::factory()->create(['email' => 'kofi@example.com']);

    app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(noticeIdentity()), 'web');

    expectNotice($user, SecurityChange::IDENTITY_LINKED);
});

it('sends nothing when the provider sign-in creates the account', function (): void {
    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(noticeIdentity(email: 'new@example.com')), 'web');

    expect($user)->not->toBeNull();
    Notification::assertNothingSent();
});

it('sends nothing when a provider already linked signs in again', function (): void {
    $user = User::factory()->create(['email' => 'kofi@example.com']);
    app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(noticeIdentity()), 'web');
    Notification::fake();

    app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, ExternalIdentity::fromSocialite(noticeIdentity()), 'web');

    Notification::assertNothingSent();
});

it('tells the account when a provider is unlinked', function (): void {
    $user = User::factory()->create();

    foreach (['google' => 'g-1', 'x' => 'x-1'] as $provider => $id) {
        Social::query()->create([
            'socialable_type' => $user::class,
            'socialable_id'   => $user->getKey(),
            'provider'        => $provider,
            'provider_id'     => $id,
            'email'           => $user->email,
        ]);
    }

    app(UnlinkSocialAccountInterface::class)->execute($user, SocialProvider::GOOGLE);

    expectNotice($user, SecurityChange::IDENTITY_UNLINKED);
});

it('sends nothing when an unlink is refused', function (): void {
    $user = User::factory()->create();
    Social::query()->create([
        'socialable_type' => $user::class,
        'socialable_id'   => $user->getKey(),
        'provider'        => 'google',
        'provider_id'     => 'g-only',
        'email'           => $user->email,
    ]);

    expect(app(UnlinkSocialAccountInterface::class)->execute($user, SocialProvider::GOOGLE))->toBeFalse();
    Notification::assertNothingSent();
});
