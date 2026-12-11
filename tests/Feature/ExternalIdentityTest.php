<?php

declare(strict_types=1);

use Laravel\Socialite\One\User as OAuthOneUser;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;

it('refuses an identity without the provider\'s identifier', function (string $id): void {
    expect(fn () => new ExternalIdentity(id: $id))->toThrow(InvalidArgumentException::class);
})->with(['empty' => '', 'whitespace' => "  \t"]);

it('carries what a Socialite driver returned', function (): void {
    $raw = ['sub' => 'g-42', 'email' => 'ama@example.com', 'email_verified' => true];
    $token = TestCredentials::secret('access');
    $refresh = TestCredentials::secret('refresh');

    $user = (new SocialiteUser)->setRaw($raw)->map([
        'id'     => 'g-42', 'name' => 'Ama Owusu', 'nickname' => 'ama', 'email' => 'ama@example.com',
        'avatar' => 'https://example.com/ama.png',
    ]);
    $user->setToken($token)->setRefreshToken($refresh)->setExpiresIn(3600);

    $identity = ExternalIdentity::fromSocialite($user);

    expect($identity->id)->toBe('g-42')
        ->and($identity->email)->toBe('ama@example.com')
        ->and($identity->name)->toBe('Ama Owusu')
        ->and($identity->nickname)->toBe('ama')
        ->and($identity->avatarUrl)->toBe('https://example.com/ama.png')
        ->and($identity->token)->toBe($token)
        ->and($identity->refreshToken)->toBe($refresh)
        ->and($identity->expiresIn)->toBe(3600)
        ->and($identity->claims)->toBe($raw);
});

it('reads an integer identifier as text, since a link is stored and found by text', function (): void {
    $user = (new SocialiteUser)->setRaw([])->map(['id' => 9001]);

    expect(ExternalIdentity::fromSocialite($user)->id)->toBe('9001');
});

it('refuses a Socialite user with no usable identifier', function (mixed $id): void {
    $user = (new SocialiteUser)->setRaw([])->map(['id' => $id]);

    expect(fn () => ExternalIdentity::fromSocialite($user))->toThrow(InvalidArgumentException::class);
})->with(['missing' => null, 'blank' => '  ', 'not text or a number' => [['g-42']]]);

it('treats a blank address as no address', function (): void {
    $user = (new SocialiteUser)->setRaw([])->map(['id' => 'g-1', 'email' => '', 'name' => ' ']);

    $identity = ExternalIdentity::fromSocialite($user);

    expect($identity->email)->toBeNull()->and($identity->name)->toBeNull();
});

it('leaves the refresh token and lifetime null for a protocol without them', function (): void {
    $user = (new OAuthOneUser)->setRaw([])->map(['id' => 'x-7']);
    $user->setToken(TestCredentials::secret('access'), TestCredentials::secret('signing'));

    $identity = ExternalIdentity::fromSocialite($user);

    expect($identity->token)->not->toBeNull()
        ->and($identity->refreshToken)->toBeNull()
        ->and($identity->expiresIn)->toBeNull();
});

it('keeps the OAuth tokens out of stack traces', function (): void {
    $sensitive = [];

    foreach ((new ReflectionMethod(ExternalIdentity::class, '__construct'))->getParameters() as $parameter) {
        if ($parameter->getAttributes(SensitiveParameter::class) !== []) {
            $sensitive[] = $parameter->getName();
        }
    }

    expect($sensitive)->toBe(['token', 'refreshToken']);
});
