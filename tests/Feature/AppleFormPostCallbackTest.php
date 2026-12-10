<?php

declare(strict_types=1);

use GuzzleHttp\Middleware;
use Illuminate\Support\Str;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Workbench\App\Models\User;
use Composer\InstalledVersions;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;

/*
 * Sign in with Apple, end to end through the browser routes: the redirect, then the form_post
 * callback Apple sends from its own servers, carrying a real RS256 identity token that the Apple
 * driver verifies against a published key set. The last test takes the session-less API instead.
 *
 * Nothing here is mocked inside the driver. The two remote calls are answered at their own seams:
 * the token endpoint through the Guzzle handler Socialite reads from `services.apple.guzzle`, and
 * the keys endpoint through the cache entry the driver reads before it would fetch
 * https://appleid.apple.com/auth/keys. The key pair is made per test, so the token is signed by a
 * key that exists nowhere else.
 */

const APPLE_CLIENT_ID = 'com.example.web';
const APPLE_KEYS_CACHE = 'socialite:Apple-JWKSet';

/**
 * Whether the installed Apple driver is 6.x. The package allows `^5.10 || ^6.0`, and 5.x checks
 * neither an identity token's audience nor its nonce, and exchanges the code before it checks the
 * state. Each case that depends on that says so, rather than passing on one version and lying on
 * the other.
 */
function appleDriverIsSix(): bool
{
    return version_compare((string) InstalledVersions::getVersion('socialiteproviders/apple'), '6.0.0.0', '>=');
}

function appleBase64Url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function appleKeyPair(): OpenSSLAsymmetricKey
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);

    if ($key === false) {
        throw new RuntimeException('OpenSSL could not generate an RSA key pair for the Apple harness.');
    }

    return $key;
}

/** The public half of `$key`, as one entry of the JWK set Apple publishes. */
function appleJwk(OpenSSLAsymmetricKey $key, string $kid): array
{
    $rsa = openssl_pkey_get_details($key)['rsa'];

    return ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256', 'n' => appleBase64Url($rsa['n']), 'e' => appleBase64Url($rsa['e'])];
}

/** An identity token in Apple's shape: a compact JWS, RS256, the key named by `kid`. */
function appleIdentityToken(OpenSSLAsymmetricKey $key, string $kid, array $claims): string
{
    $signingInput = appleBase64Url(json_encode(['kid' => $kid, 'alg' => 'RS256'], JSON_THROW_ON_ERROR))
        . '.' . appleBase64Url(json_encode($claims, JSON_THROW_ON_ERROR));

    openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256);

    return $signingInput . '.' . appleBase64Url($signature);
}

/** The claims Apple puts in an identity token for a first sign-in with a verified address. */
function appleClaims(string $nonce, array $overrides = []): array
{
    $now = time();

    return [
        'iss'             => 'https://appleid.apple.com',
        'aud'             => APPLE_CLIENT_ID,
        'iat'             => $now,
        'exp'             => $now + 600,
        'sub'             => '001234.0a1b2c3d4e5f.1234',
        'nonce'           => $nonce,
        'nonce_supported' => true,
        'email'           => 'ada@example.com',
        // Apple sends the string, not a boolean; the resolver accepts both.
        'email_verified' => 'true',
        'auth_time'      => $now,
        ...$overrides,
    ];
}

/**
 * Point Socialite's Apple driver at a fake token endpoint and the given key set.
 *
 * @param array<int, Response> $responses what the token endpoint answers, in order
 * @param array<int, array<string, mixed>> $sent every request the driver made, by reference
 */
function fakeApple(array $responses, array &$sent, array $keys): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));

    config()->set('services.apple', [
        'client_id'     => APPLE_CLIENT_ID,
        'client_secret' => TestCredentials::secret('client'),
        'redirect'      => 'https://app.test/auth/social/apple/callback',
        // Socialite builds the driver's Guzzle client from these options, so the code exchange
        // goes to the mock handler. Unknown hosts would fail the request, not reach a network.
        'guzzle' => ['handler' => $stack],
    ]);

    // The driver reads Apple's keys through this entry and fetches them only on a miss.
    Cache::put(APPLE_KEYS_CACHE, ['keys' => $keys], 300);
}

function appleTokenResponse(string $idToken): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'access_token'  => TestCredentials::secret('access'),
        'token_type'    => 'Bearer',
        'expires_in'    => 3600,
        'refresh_token' => TestCredentials::secret('refresh'),
        'id_token'      => $idToken,
    ], JSON_THROW_ON_ERROR));
}

/**
 * Start a sign-in through the redirect route, and return what Apple would be sent: the state and
 * the nonce the identity token must carry.
 *
 * @return array{state: string, nonce: string, query: array<string, string>}
 */
function beginAppleSignIn(): array
{
    $location = test()->get('/auth/social/apple')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

    // In production each request builds its own driver; in one test process Socialite would hand
    // the callback the driver the redirect built, still holding the redirect's request.
    app(SocialiteFactory::class)->forgetDrivers();

    return ['state' => $query['state'], 'nonce' => $query['nonce'], 'query' => $query];
}

/** POST the callback the way Apple's servers do: a form, with the first sign-in's `user` JSON. */
function postAppleCallback(string $state, string $code = 'apple-authorization-code'): Illuminate\Testing\TestResponse
{
    return test()->post('/auth/social/apple/callback', [
        'code'  => $code,
        'state' => $state,
        'user'  => json_encode(['name' => ['firstName' => 'Ada', 'lastName' => 'Lovelace'], 'email' => 'ada@example.com'], JSON_THROW_ON_ERROR),
    ]);
}

beforeEach(function (): void {
    // The preset mounts `login`; this package's harness has none, and a refused callback lands there.
    Route::get('/login', fn (): string => 'login')->name('login');
    Route::getRoutes()->refreshNameLookups();
});

it('asks Apple for a form_post callback carrying a state and a nonce', function (): void {
    $sent = [];
    fakeApple([], $sent, []);

    $attempt = beginAppleSignIn();

    expect($attempt['query'])->toMatchArray([
        'client_id'     => APPLE_CLIENT_ID,
        'redirect_uri'  => 'https://app.test/auth/social/apple/callback',
        'response_type' => 'code',
        'response_mode' => 'form_post',
    ])
        ->and($attempt['state'])->not->toBe('')
        ->and($attempt['nonce'])->not->toBe('')
        ->and($sent)->toBeEmpty();
});

it('signs a new person in from a verified Apple identity token', function (): void {
    $key = appleKeyPair();
    $sent = [];
    fakeApple([], $sent, [appleJwk($key, 'apple-key-1')]);
    $attempt = beginAppleSignIn();
    fakeApple([appleTokenResponse(appleIdentityToken($key, 'apple-key-1', appleClaims($attempt['nonce'])))], $sent, [appleJwk($key, 'apple-key-1')]);

    postAppleCallback($attempt['state'], code: 'apple-authorization-code')
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $user = User::query()->sole();
    $social = Social::query()->sole();

    $this->assertAuthenticatedAs($user);
    expect($user->email)->toBe('ada@example.com')
        // The name comes from the `user` field Apple posts on a first sign-in, never from the token.
        ->and($user->name)->toBe('Ada Lovelace')
        ->and($social->provider)->toBe(SocialProvider::APPLE)
        ->and($social->provider_id)->toBe('001234.0a1b2c3d4e5f.1234')
        ->and($social->socialable->is($user))->toBeTrue();

    // One request left the driver: the code exchange, as the client, to Apple's token endpoint.
    expect($sent)->toHaveCount(1);
    $exchange = $sent[0]['request'];
    parse_str((string) $exchange->getBody(), $form);

    expect($exchange->getMethod())->toBe('POST')
        ->and((string) $exchange->getUri())->toBe('https://appleid.apple.com/auth/token')
        ->and($exchange->getHeaderLine('Authorization'))->toBe('Basic ' . base64_encode(APPLE_CLIENT_ID . ':' . config('services.apple.client_secret')))
        ->and($form)->toMatchArray([
            'grant_type'   => 'authorization_code',
            'code'         => 'apple-authorization-code',
            'redirect_uri' => 'https://app.test/auth/social/apple/callback',
        ]);
});

it('links a verified Apple identity to the account that already holds its address', function (): void {
    $existing = User::factory()->create(['email' => 'ada@example.com', 'name' => 'Ada']);
    $key = appleKeyPair();
    $sent = [];
    fakeApple([], $sent, [appleJwk($key, 'apple-key-1')]);
    $attempt = beginAppleSignIn();
    fakeApple([appleTokenResponse(appleIdentityToken($key, 'apple-key-1', appleClaims($attempt['nonce'])))], $sent, [appleJwk($key, 'apple-key-1')]);

    postAppleCallback($attempt['state'])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($existing);
    expect(User::query()->count())->toBe(1)
        ->and(Social::query()->sole()->socialable->is($existing))->toBeTrue()
        ->and($existing->fresh()->name)->toBe('Ada');
});

it('refuses an identity token it cannot trust, without signing anyone in', function (Closure $forge): void {
    $key = appleKeyPair();
    $sent = [];
    fakeApple([], $sent, [appleJwk($key, 'apple-key-1')]);
    $attempt = beginAppleSignIn();

    [$skip, $token] = $forge($key, $attempt['nonce']);

    if ($skip !== null) {
        $this->markTestSkipped($skip);
    }

    fakeApple([appleTokenResponse($token)], $sent, [appleJwk($key, 'apple-key-1')]);

    postAppleCallback($attempt['state'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('laranail/authkit-social-login::messages.authentication_failed')]);

    $this->assertGuest();
    // The code was exchanged -- Apple's token is only seen after it -- and then refused.
    expect($sent)->toHaveCount(1)
        ->and(User::query()->count())->toBe(0)
        ->and(Social::query()->count())->toBe(0)
        // Refused on the token, not on the keys: the published set was read and is untouched.
        ->and(Cache::get(APPLE_KEYS_CACHE))->toBe(['keys' => [appleJwk($key, 'apple-key-1')]]);
})->with([
    'signed by another key under the published kid' => fn (OpenSSLAsymmetricKey $key, string $nonce): array => [null, appleIdentityToken(appleKeyPair(), 'apple-key-1', appleClaims($nonce))],
    'signed by a key Apple never published'         => fn (OpenSSLAsymmetricKey $key, string $nonce): array => [null, appleIdentityToken(appleKeyPair(), 'apple-key-2', appleClaims($nonce))],
    'issued for another client'                     => fn (OpenSSLAsymmetricKey $key, string $nonce): array => [
        appleDriverIsSix() ? null : 'socialiteproviders/apple 5.x does not check an identity token\'s audience.',
        appleIdentityToken($key, 'apple-key-1', appleClaims($nonce, ['aud' => 'com.attacker.web'])),
    ],
    'expired'                            => fn (OpenSSLAsymmetricKey $key, string $nonce): array => [null, appleIdentityToken($key, 'apple-key-1', appleClaims($nonce, ['iat' => time() - 1200, 'exp' => time() - 600]))],
    'issued by someone other than Apple' => fn (OpenSSLAsymmetricKey $key, string $nonce): array => [null, appleIdentityToken($key, 'apple-key-1', appleClaims($nonce, ['iss' => 'https://attacker.example']))],
    'carrying another sign-in\'s nonce'  => fn (OpenSSLAsymmetricKey $key, string $nonce): array => [
        // 5.x reads the nonce only to copy a matching state into the session, then checks the state
        // the browser posted; a token minted for another sign-in passes. Shaped as either version
        // writes a nonce (5.x: `<uuid>.<state>`), so neither refuses it for being malformed.
        appleDriverIsSix() ? null : 'socialiteproviders/apple 5.x does not bind the identity token to the sign-in that asked for it.',
        appleIdentityToken($key, 'apple-key-1', appleClaims(Str::uuid() . '.' . bin2hex(random_bytes(20)))),
    ],
]);

it('refuses a callback whose state is not the one it handed out', function (): void {
    $key = appleKeyPair();
    $sent = [];
    fakeApple([], $sent, [appleJwk($key, 'apple-key-1')]);
    $attempt = beginAppleSignIn();
    fakeApple([appleTokenResponse(appleIdentityToken($key, 'apple-key-1', appleClaims($attempt['nonce'])))], $sent, [appleJwk($key, 'apple-key-1')]);

    postAppleCallback(bin2hex(random_bytes(20)))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    // 6.x refuses before the code is exchanged; 5.x exchanges it first, then refuses.
    expect($sent)->toHaveCount(appleDriverIsSix() ? 0 : 1)
        ->and(User::query()->count())->toBe(0)
        ->and(Social::query()->count())->toBe(0);
});

it('keeps the name Apple posts with a first sign-in through the session-less API', function (): void {
    // The API takes the code, state and binding as its own input, and hands the driver everything
    // else the client relays. Apple sends the person's name only as this `user` object, only on the
    // first sign-in, and never in the identity token; dropped here, it is gone for good.
    $key = appleKeyPair();
    $sent = [];
    fakeApple([], $sent, [appleJwk($key, 'apple-key-1')]);
    $attempt = $this->getJson('/api/auth/social/apple/redirect')->assertOk()->json('data');
    parse_str((string) parse_url($attempt['url'], PHP_URL_QUERY), $query);

    app(SocialiteFactory::class)->forgetDrivers();
    fakeApple([appleTokenResponse(appleIdentityToken($key, 'apple-key-1', appleClaims($query['nonce'])))], $sent, [appleJwk($key, 'apple-key-1')]);

    $this->postJson('/api/auth/social/apple/callback', [
        'code'    => 'apple-authorization-code',
        'state'   => $attempt['state'],
        'binding' => $attempt['binding'],
        'user'    => json_encode(['name' => ['firstName' => 'Ada', 'lastName' => 'Lovelace'], 'email' => 'ada@example.com'], JSON_THROW_ON_ERROR),
    ])->assertOk()->assertJsonPath('status', 'ok');

    $user = User::query()->sole();
    parse_str((string) $sent[0]['request']->getBody(), $exchange);

    expect($user->name)->toBe('Ada Lovelace')
        ->and($user->email)->toBe('ada@example.com')
        ->and(Social::query()->sole()->provider_id)->toBe('001234.0a1b2c3d4e5f.1234')
        ->and($sent)->toHaveCount(1)
        ->and($exchange['code'])->toBe('apple-authorization-code')
        ->and($exchange)->not->toHaveKey('binding');
});
