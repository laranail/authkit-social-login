<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Store;
use Workbench\App\Models\User;
use Illuminate\Support\Facades\Event;
use Workbench\App\Models\VerifyingUser;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Session\ArraySessionHandler;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Enums\IdentityLinkFailure;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Events\IdentityLinked;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Support\SocialWebRoutes;
use Simtabi\Laranail\AuthKit\Exceptions\IdentityLinkException;
use Simtabi\Laranail\AuthKit\Contracts\AccountLockoutInterface;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Simtabi\Laranail\AuthKit\Social\Actions\ConnectSocialAccount;
use Simtabi\Laranail\AuthKit\Social\Http\Middleware\VerifyCsrfWhenSessionExists;

function connectIdentity(string $id = '123456789'): SocialiteUser
{
    $raw = [
        'id'             => $id,
        'name'           => 'John Doe',
        'nickname'       => 'johndoe',
        'email'          => 'john@example.com',
        'avatar'         => 'https://example.com/avatar.jpg',
        'email_verified' => true,
    ];

    $user = new SocialiteUser;
    $user->setRaw($raw);
    $user->map($raw);
    $user->token = 'mock-token';
    $user->refreshToken = 'mock-refresh-token';
    $user->expiresIn = 3600;

    return $user;
}

function connectSession(bool $confirmed = true, ?string $id = null): Store
{
    $store = new Store('authkit_connect_test', new ArraySessionHandler(120), $id ?? Str::random(40));
    $store->start();

    if ($confirmed) {
        $store->put('auth.password_confirmed_at', time());
    }

    return $store;
}

function connectRequest(Store $session, string $provider = 'google', string $leg = 'connect'): Request
{
    $uri = "/auth/social/{$provider}/{$leg}";
    $method = $leg === 'connect' ? 'POST' : 'GET';
    $request = Request::create(uri: $uri, method: $method);
    $request->setRouteResolver(fn () => (new Route($method, "/auth/social/{provider}/{$leg}", []))->bind($request));
    $request->route()->setParameter('provider', $provider);
    $request->setLaravelSession($session);

    return $request;
}

function connector(): ConnectSocialAccount
{
    return app(ConnectSocialAccount::class);
}

function ownedIdentity(User $owner, string $id = '123456789'): Social
{
    return Social::query()->create([
        'socialable_type' => $owner::class,
        'socialable_id'   => $owner->getAuthIdentifier(),
        'provider'        => SocialProvider::GOOGLE,
        'provider_id'     => $id,
        'name'            => 'John Doe',
        'email'           => 'john@example.com',
    ]);
}

function refusal(callable $callback): IdentityLinkFailure
{
    try {
        $callback();
    } catch (IdentityLinkException $exception) {
        return $exception->failure;
    }

    throw new RuntimeException('Expected the connect attempt to be refused, and it was not.');
}

const CB = 'https://app.test/auth/social/google/connect/callback';

/* ------------------------------------------------------------------ starting */

it('refuses to start without a recently confirmed credential', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();

    $reason = refusal(fn () => connector()->start(
        request: connectRequest(connectSession(confirmed: false)),
        user: $user,
        guard: 'web',
        callbackUrl: CB,
    ));

    expect($reason)->toBe(IdentityLinkFailure::RecentAuthenticationRequired);
});

it('starts an attempt and parks the token for the trip to the provider', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $session = connectSession();

    $result = connector()->start(connectRequest($session), $user, 'web', CB);

    expect($result->url)->toBeString()->not->toBe('')
        ->and(strlen($result->token))->toBe(64)
        ->and($session->get(ConnectSocialAccount::SESSION_KEY))->toBe($result->token);
});

/* ---------------------------------------------------------------- the four #12 names */

it('links the identity to the user who started the attempt', function (): void {
    Event::fake([IdentityLinked::class]);
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $session = connectSession();

    connector()->start(connectRequest($session), $user, 'web', CB);
    $social = connector()->complete(connectRequest($session, leg: 'connect/callback'), $user, 'web', CB);

    expect(Social::query()->count())->toBe(1)
        ->and($social->socialable_id)->toBe($user->getAuthIdentifier())
        ->and($social->provider_id)->toBe('123456789');
    Event::assertDispatchedTimes(IdentityLinked::class, 1);

});

it('refuses a replayed callback', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $session = connectSession();

    connector()->start(connectRequest($session), $user, 'web', CB);
    connector()->complete(connectRequest($session, leg: 'connect/callback'), $user, 'web', CB);

    $reason = refusal(fn () => connector()->complete(
        connectRequest($session, leg: 'connect/callback'),
        $user,
        'web',
        CB,
    ));

    expect($reason)->toBe(IdentityLinkFailure::IntentInvalid)
        ->and(Social::query()->count())->toBe(1);
});

it('refuses an attempt finished by a different account', function (): void {
    Socialite::fake('google', connectIdentity());
    $initiator = User::factory()->create();
    $other = User::factory()->create();
    $session = connectSession();

    connector()->start(connectRequest($session), $initiator, 'web', CB);

    $reason = refusal(fn () => connector()->complete(
        connectRequest($session, leg: 'connect/callback'),
        $other,
        'web',
        CB,
    ));

    expect($reason)->toBe(IdentityLinkFailure::IntentMismatch)
        ->and(Social::query()->count())->toBe(0);
});

it('refuses an identity already linked elsewhere, and leaves it with its owner', function (): void {
    Event::fake([IdentityLinked::class]);
    Socialite::fake('google', connectIdentity());
    $owner = User::factory()->create(['email' => 'owner@example.com']);
    $user = User::factory()->create(['email' => 'connector@example.com']);
    $link = ownedIdentity($owner);
    $session = connectSession();

    connector()->start(connectRequest($session), $user, 'web', CB);

    $reason = refusal(fn () => connector()->complete(
        connectRequest($session, leg: 'connect/callback'),
        $user,
        'web',
        CB,
    ));

    expect($reason)->toBe(IdentityLinkFailure::IdentityOwnedByAnotherUser)
        ->and(Social::query()->count())->toBe(1)
        ->and($link->fresh()->socialable_id)->toBe($owner->getAuthIdentifier());
    Event::assertDispatchedTimes(IdentityLinked::class, 0);

});

/* ------------------------------------------------------------------ properties */

it('is idempotent for an identity this user already owns', function (): void {
    Event::fake([IdentityLinked::class]);
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $existing = ownedIdentity($user);
    $session = connectSession();

    connector()->start(connectRequest($session), $user, 'web', CB);
    $social = connector()->complete(connectRequest($session, leg: 'connect/callback'), $user, 'web', CB);

    expect(Social::query()->count())->toBe(1)
        ->and($social->getKey())->toBe($existing->getKey());
    Event::assertDispatchedTimes(IdentityLinked::class, 0);

});

it('signs nobody in while connecting', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $session = connectSession();

    connector()->start(connectRequest($session), $user, 'web', CB);
    connector()->complete(connectRequest($session, leg: 'connect/callback'), $user, 'web', CB);

    expect(auth()->guard('web')->check())->toBeFalse();
});

/*
 * The distinction the issue asks for is which endpoint you reach, not what the resolver infers.
 * Sign-in stays behind `guest`; connecting is behind `auth`.
 */
it('mounts connecting behind auth and signing in behind guest', function (): void {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->mapWithKeys(fn ($route): array => [$route->getName() => $route->gatherMiddleware()])
        ->filter(fn ($m, $name): bool => is_string($name) && str_contains($name, 'social.'));

    $connect = $routes->first(fn ($m, $name): bool => str_ends_with((string) $name, 'social.connect'));
    $callback = $routes->first(fn ($m, $name): bool => str_ends_with((string) $name, 'social.connect.callback'));
    $signIn = $routes->first(fn ($m, $name): bool => str_ends_with((string) $name, 'social.redirect'));

    expect($connect)->not->toBeNull()
        ->and($callback)->not->toBeNull()
        ->and($signIn)->not->toBeNull()
        ->and(collect($connect)->contains(fn ($m): bool => str_starts_with((string) $m, 'auth:')))->toBeTrue()
        ->and(collect($callback)->contains(fn ($m): bool => str_starts_with((string) $m, 'auth:')))->toBeTrue()
        ->and(collect($signIn)->contains(fn ($m): bool => str_starts_with((string) $m, 'guest:')))->toBeTrue();
});

/* ---------------------------------------------------------------- outages */

it('names the provider, and keeps the cause, when connecting cannot reach it', function (Throwable $failure): void {
    unreachableGoogle($failure);
    $user = User::factory()->create();
    $session = connectSession();

    connector()->start(connectRequest($session), $user, 'web', CB);

    try {
        connector()->complete(connectRequest($session, leg: 'connect/callback'), $user, 'web', CB);
    } catch (Simtabi\Laranail\AuthKit\Social\Exceptions\SocialProviderUnavailableException $exception) {
        expect($exception->provider)->toBe('google')
            ->and($exception->getPrevious())->toBe($failure);

        return;
    }

    throw new RuntimeException('Expected the connect callback to report the provider unavailable.');
})->with([
    'the network'      => fn () => new GuzzleHttp\Exception\ConnectException('cURL error 7', new GuzzleHttp\Psr7\Request('POST', 'https://oauth2.googleapis.com/token')),
    'a provider error' => fn () => new GuzzleHttp\Exception\ServerException('Bad Gateway', new GuzzleHttp\Psr7\Request('POST', 'https://oauth2.googleapis.com/token'), new GuzzleHttp\Psr7\Response(502)),
]);

/* --------------------------------------------------- POST-only, CSRF and throttle */

it('exposes connect start only as a CSRF-protected POST route behind a named throttle', function (): void {
    $route = app('router')->getRoutes()->getByName('laranail-social.social.connect');
    expect($route)->not->toBeNull()
        ->and($route->methods())->toBe(['POST']);

    $middleware = app('router')->gatherRouteMiddleware($route);
    $csrf = [
        PreventRequestForgery::class,
        Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    ];

    expect($route->gatherMiddleware())->toContain('throttle:' . SocialWebRoutes::CONNECT_THROTTLE)
        ->and(collect($middleware)->contains(fn ($name): bool => is_string($name) && str_ends_with($name, ':' . SocialWebRoutes::CONNECT_THROTTLE)))->toBeTrue()
        ->and(collect($middleware)->contains(fn ($name): bool => in_array($name, $csrf, true)))->toBeTrue()
        ->and(array_intersect($route->excludedMiddleware(), $csrf))->toBe([]);
});

it('does not start a connect over GET', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get('/auth/social/google/connect')
        ->assertStatus(405);

    expect(session(ConnectSocialAccount::SESSION_KEY))->toBeNull();
});

it('starts a connect with POST from a fresh session confirmation', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post('/auth/social/google/connect');

    $response->assertRedirect('https://socialite.fake/google/authorize');
    expect(session(ConnectSocialAccount::SESSION_KEY))->toBeString()->toHaveLength(64);
});

it('accepts the reauthentication password from the POST body', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => TestCredentials::password('factory')]);

    $response->assertRedirect('https://socialite.fake/google/authorize');
    expect(session('auth.password_confirmed_at'))->not->toBeNull();
});

it('ignores a password supplied in the query string', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->post('/auth/social/google/connect?password=' . urlencode(TestCredentials::password('factory')));

    $response->assertRedirect('/auth/user/social-accounts')->assertSessionHasErrors('provider');
    expect(session('auth.password_confirmed_at'))->toBeNull()
        ->and(session(ConnectSocialAccount::SESSION_KEY))->toBeNull();
});

it('throttles repeated connect starts per account', function (): void {
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post('/auth/social/google/connect')
            ->assertRedirect('https://socialite.fake/google/authorize');
    }

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post('/auth/social/google/connect')
        ->assertStatus(429);
});

/* --------------------------------------------------- account lockout accounting */

it('counts failed password reauthentication toward account lockout', function (): void {
    config()->set('laranail.authkit.lockout.max_attempts', 2);
    config()->set('laranail.authkit.lockout.duration_minutes', null);

    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $lockout = app(AccountLockoutInterface::class);
    $wrong = TestCredentials::password('wrong');

    expect(TestCredentials::password('factory'))->not->toBe($wrong);
    $lockout->assertUnlocked($user, 'web');

    $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => $wrong])
        ->assertRedirect('/auth/user/social-accounts')->assertSessionHasErrors('provider');

    expect($lockout->retryAfter($user, 'web'))->toBe(0);

    $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => $wrong])
        ->assertStatus(429);

    expect($lockout->retryAfter($user, 'web'))->toBe(AccountLockoutInterface::UNTIL_RESET);

    // Even the right password cannot start a connect while the account is locked.
    $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => TestCredentials::password('factory')])
        ->assertStatus(429);

    expect(session('auth.password_confirmed_at'))->toBeNull()
        ->and(session(ConnectSocialAccount::SESSION_KEY))->toBeNull();
});

it('clears accumulated lockout failures when connect start succeeds', function (): void {
    config()->set('laranail.authkit.lockout.max_attempts', 2);
    config()->set('laranail.authkit.lockout.duration_minutes', null);

    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $lockout = app(AccountLockoutInterface::class);
    $wrong = TestCredentials::password('wrong');
    $right = TestCredentials::password('factory');

    $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => $wrong])
        ->assertRedirect('/auth/user/social-accounts')->assertSessionHasErrors('provider');

    $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => $right])
        ->assertRedirect('https://socialite.fake/google/authorize');

    expect($lockout->retryAfter($user, 'web'))->toBe(0);

    // The earlier failure was cleared by the success, so one more failure must not lock.
    $this->flushSession();

    $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => $wrong])
        ->assertRedirect('/auth/user/social-accounts')->assertSessionHasErrors('provider');

    expect($lockout->retryAfter($user, 'web'))->toBe(0);
});

it('does not charge an unverified-address refusal to the password lockout', function (): void {
    config()->set('laranail.authkit.lockout.max_attempts', 1);
    config()->set('laranail.authkit.lockout.duration_minutes', null);
    config()->set('auth.providers.users.model', VerifyingUser::class);

    Socialite::fake('google', connectIdentity());
    $user = VerifyingUser::query()->create([
        'name'     => 'Unverified Member',
        'email'    => 'unverified@example.com',
        'password' => TestCredentials::password('factory'),
    ]);
    $lockout = app(AccountLockoutInterface::class);

    $this->actingAs($user)
        ->post('/auth/social/google/connect', ['password' => TestCredentials::password('wrong')])
        ->assertRedirect('/auth/user/social-accounts')->assertSessionHasErrors('provider');

    expect($lockout->retryAfter($user, 'web'))->toBe(0)
        ->and(session('auth.password_confirmed_at'))->toBeNull();
});

it('counts a password that is not a string toward account lockout', function (mixed $guess): void {
    config()->set('laranail.authkit.lockout.max_attempts', 1);
    config()->set('laranail.authkit.lockout.duration_minutes', null);
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();

    $response = $this->actingAs($user)->postJson('/auth/social/google/connect', ['password' => $guess]);

    // AuthKit casts the input to a string before checking it, so a number or a boolean used to be
    // checked as a password while the lockout never heard of it. Neither is read at all now.
    $response->assertStatus(422);
    expect(app(AccountLockoutInterface::class)->retryAfter($user, 'web'))->toBe(0)
        ->and(session('auth.password_confirmed_at'))->toBeNull();
})->with(['a number' => [12345678], 'a boolean' => [true], 'a list' => [['guess']]]);

it('does not accept a numeric password sent as a JSON number', function (): void {
    Socialite::fake('google', connectIdentity());
    $digits = (string) random_int(10_000_000, 99_999_999);
    $user = User::factory()->create(['password' => $digits]);

    $this->actingAs($user)
        ->postJson('/auth/social/google/connect', ['password' => (int) $digits])
        ->assertStatus(422);

    expect(session(ConnectSocialAccount::SESSION_KEY))->toBeNull();
});

it('keeps lockout failures when a start rode on an earlier session confirmation', function (): void {
    config()->set('laranail.authkit.lockout.max_attempts', 2);
    config()->set('laranail.authkit.lockout.duration_minutes', null);
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $lockout = app(AccountLockoutInterface::class);
    $lockout->recordFailure($user, 'web');

    // No password is checked here, so nothing has earned a reset of the count. The body password is
    // deliberately wrong: with a confirmed session, linking never looks at it.
    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post('/auth/social/google/connect', ['password' => TestCredentials::password('wrong')])
        ->assertRedirect('https://socialite.fake/google/authorize');

    $lockout->recordFailure($user, 'web');

    expect($lockout->retryAfter($user, 'web'))->toBe(AccountLockoutInterface::UNTIL_RESET);
});

it('gives two kinds of account with the same key their own connect throttle', function (): void {
    $limiter = app(Illuminate\Cache\RateLimiter::class)->limiter(SocialWebRoutes::CONNECT_THROTTLE);
    $keyFor = function (object $account) use ($limiter): string {
        $request = Request::create('/auth/social/google/connect', 'POST');
        $request->setUserResolver(fn (): object => $account);

        return $limiter($request)->key;
    };

    expect($keyFor((new User)->forceFill(['id' => 1])))
        ->not->toBe($keyFor((new VerifyingUser)->forceFill(['id' => 1])));
});

it('checks CSRF when there is a session, and lets a sessionless token client through', function (): void {
    // Laravel skips the check under test, so the middleware it delegates to is made to run it.
    app()->instance(PreventRequestForgery::class, new class(app(), app('encrypter')) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
    $middleware = app(VerifyCsrfWhenSessionExists::class);
    $next = static fn (): Illuminate\Http\Response => response('passed');

    $sessionless = Request::create('/auth/social/google/connect', 'POST');
    expect($middleware->handle($sessionless, $next, PreventRequestForgery::class)->getContent())->toBe('passed');

    $browser = connectRequest(connectSession());
    expect(fn (): mixed => $middleware->handle($browser, $next, PreventRequestForgery::class))
        ->toThrow(Illuminate\Session\TokenMismatchException::class);

    $route = app('router')->getRoutes()->getByName('laranail-social.social.connect');
    expect($route->gatherMiddleware())
        ->toContain(VerifyCsrfWhenSessionExists::class . ':' . PreventRequestForgery::class);
});

it('renders a CSRF-protected POST form for connecting a provider', function (): void {
    config()->set('laranail.authkit-social-login.providers', ['google']);
    config()->set('laranail.authkit-social-login.google.client_id', 'google-client');
    $user = User::factory()->create();
    $connectUrl = route('laranail-social.social.connect', ['provider' => 'google']);

    $this->actingAs($user)
        ->get('/auth/user/social-accounts')
        ->assertOk()
        ->assertSee('method="POST"', false)
        ->assertSee('action="' . $connectUrl . '"', false)
        ->assertSee('name="_token"', false)
        ->assertDontSee('href="' . $connectUrl . '"', false);
});

it('refuses to connect a Google account outside the configured Workspace domain', function (): void {
    config()->set('laranail.authkit-social-login.google.with', ['hd' => 'example.org']);
    Socialite::fake('google', connectIdentity());
    $user = User::factory()->create();
    $session = connectSession();

    connector()->start(connectRequest($session), $user, 'web', CB);

    expect(fn () => connector()->complete(connectRequest($session, leg: 'connect/callback'), $user, 'web', CB))
        ->toThrow(Illuminate\Validation\ValidationException::class)
        ->and(Social::query()->count())->toBe(0);
});
