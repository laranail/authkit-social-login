<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Simtabi\Laranail\AuthKit\Support\AuthKit;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

// An account with a second factor enrolled asks for it at every sign-in. A provider sign-in is the
// first factor, the way a password is, so it must stop at the challenge too.

function enrolledWithGoogle(): User
{
    $user = User::factory()->create(['email' => 'esi@example.com']);
    $user->forceFill([
        'two_factor_method'       => 'totp',
        'two_factor_secret'       => Crypt::encryptString(TestCredentials::secret('factor')),
        'two_factor_confirmed_at' => now(),
    ])->save();

    Social::query()->create([
        'socialable_type' => $user::class,
        'socialable_id'   => $user->getKey(),
        'provider'        => 'google',
        'provider_id'     => 'esi-google',
        'email'           => 'esi@example.com',
    ]);

    return $user;
}

beforeEach(function (): void {
    // The application's own sign-in page, which a refused callback returns to.
    Route::get('/login', fn () => 'login')->middleware('web')->name('login');
    Route::getRoutes()->refreshNameLookups();
});

function esiIdentity(): SocialiteUser
{
    $raw = ['id' => 'esi-google', 'name' => 'Esi Owusu', 'email' => 'esi@example.com', 'email_verified' => true];

    $identity = new SocialiteUser;
    $identity->setRaw($raw);
    $identity->map($raw);
    $identity->token = 'esi-token';

    return $identity;
}

it('does not sign a browser in on a provider alone when a second factor is enrolled', function (): void {
    enrolledWithGoogle();
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());

    $this->get('/auth/social/google/callback?code=provider-code&state=s')->assertRedirect('/login');

    $this->assertGuest();
});

it('hands the browser to the challenge page with the sign-in pending', function (): void {
    $user = enrolledWithGoogle();
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());
    // authkit-preset registers the real page; this stands in for it.
    Route::get('/auth/two-factor-challenge', fn () => 'challenge')->middleware('web')->name('two-factor.challenge');
    Route::getRoutes()->refreshNameLookups();

    $this->get('/auth/social/google/callback?code=provider-code&state=s')
        ->assertRedirect('/auth/two-factor-challenge')
        ->assertSessionHas(AuthKit::TWO_FACTOR_PENDING, ['user_id' => $user->getKey(), 'guard' => 'web', 'remember' => false]);

    $this->assertGuest();
});

it('refuses the browser sign-in when there is no challenge page to finish it on', function (): void {
    enrolledWithGoogle();
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());

    $this->get('/auth/social/google/callback?code=provider-code&state=s')
        ->assertRedirect('/login')
        ->assertSessionHasErrors('email')
        ->assertSessionMissing(AuthKit::TWO_FACTOR_PENDING);

    $this->assertGuest();
});

it('issues no token on a provider alone when a second factor is enrolled', function (): void {
    enrolledWithGoogle();
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());

    $response = $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...apiSignInAttempt('google')]);

    $response->assertStatus(202)
        ->assertJsonPath('status', 'mfa_required')
        ->assertJsonPath('data.method', 'totp')
        ->assertHeader('Cache-Control', 'no-store, private');
    expect($response->json('data.challenge_token'))->toBeString()
        ->and($response->json('data.token'))->toBeNull()
        ->and($response->getContent())->not->toContain('|');
});

it('signs in with a token once the challenge is answered with a recovery code', function (): void {
    $user = enrolledWithGoogle();
    $user->forceFill(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(['esi-recovery-1']))])->save();
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());

    $challenge = $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...apiSignInAttempt('google')])
        ->json('data.challenge_token');

    $this->postJson('/api/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => 'esi-recovery-1'])
        ->assertOk()
        ->assertJsonPath('status', 'success');
});

it('still signs in on the provider alone when no second factor is enrolled', function (): void {
    $user = enrolledWithGoogle();
    $user->forceFill(['two_factor_method' => 'none', 'two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());

    $this->get('/auth/social/google/callback?code=provider-code&state=s')->assertRedirect();

    $this->assertAuthenticatedAs($user);
});

it('returns no account to a JSON browser callback that still owes a second factor', function (): void {
    enrolledWithGoogle();
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());

    $response = $this->getJson('/auth/social/google/callback?code=provider-code&state=s');

    $response->assertStatus(202)->assertJsonPath('status', 'mfa_required');
    expect($response->getContent())->not->toContain('esi@example.com');
    $this->assertGuest();
});

it('returns no account to a JSON browser callback for a disabled account', function (): void {
    $user = enrolledWithGoogle();
    $user->forceFill(['two_factor_method' => 'none', 'two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $this->app->instance(Simtabi\Laranail\AuthKit\Contracts\AccountStatusInterface::class, new class implements Simtabi\Laranail\AuthKit\Contracts\AccountStatusInterface
    {
        public function canSignIn(Illuminate\Contracts\Auth\Authenticatable $user): bool
        {
            return false;
        }
    });
    Socialite::fake(driver: SocialProvider::GOOGLE->driver(), user: esiIdentity());

    $response = $this->getJson('/auth/social/google/callback?code=provider-code&state=s');

    $response->assertStatus(422)->assertJsonPath('status', 'failed');
    expect($response->getContent())->not->toContain('esi@example.com');
});
