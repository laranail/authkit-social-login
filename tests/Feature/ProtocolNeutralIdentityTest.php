<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Actions\ProvisionSocialUser;
use Simtabi\Laranail\AuthKit\Social\Actions\ResolveSocialIdentity;
use Simtabi\Laranail\AuthKit\Social\Actions\CreateSocialAccountAction;

/** What a SAML assertion or an OIDC claim set becomes: no OAuth tokens, only claims. */
function assertedIdentity(bool $verified = true): ExternalIdentity
{
    return new ExternalIdentity(
        id: 'idp-7c1f',
        email: 'Esi.Mensah@example.com',
        name: 'Esi Mensah',
        claims: ['email' => 'esi.mensah@example.com', 'email_verified' => $verified],
    );
}

it('signs up and links an identity that never went through Socialite', function (): void {
    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, assertedIdentity(), 'web');

    $link = Social::query()->where('provider_id', 'idp-7c1f')->sole();

    expect($user?->getAttribute('email'))->toBe('esi.mensah@example.com')
        ->and($user?->getAttribute('name'))->toBe('Esi Mensah')
        ->and($link->socialable_id)->toBe($user?->getAuthIdentifier())
        ->and($link->token)->toBeNull()
        ->and($link->refresh_token)->toBeNull()
        ->and($link->expires_at)->toBeNull();
});

it('finds the same account by the provider\'s identifier on the next sign-in', function (): void {
    $first = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, assertedIdentity(), 'web');
    $second = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, assertedIdentity(), 'web');

    expect($second?->getAuthIdentifier())->toBe($first?->getAuthIdentifier())
        ->and(User::query()->count())->toBe(1)
        ->and(Social::query()->count())->toBe(1);
});

it('still leaves the address\'s trust to the provider', function (): void {
    expect(app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, assertedIdentity(verified: false), 'web'))->toBeNull()
        ->and(User::query()->count())->toBe(0)
        ->and(Social::query()->count())->toBe(0);
});

function legacyGoogleUser(): SocialiteUser
{
    $raw = ['id' => 'legacy-1', 'name' => 'Kojo Asante', 'email' => 'kojo@example.com', 'email_verified' => true];

    return (new SocialiteUser)->setRaw($raw)->map($raw);
}

it('still accepts a Socialite user at the default lookup, as before 0.4', function (): void {
    $user = app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, legacyGoogleUser(), 'web');

    expect($user?->getAttribute('email'))->toBe('kojo@example.com')
        ->and(Social::query()->where('provider_id', 'legacy-1')->exists())->toBeTrue();
});

it('says that passing a Socialite user is deprecated, naming the method', function (Closure $call, string $method): void {
    $this->withoutDeprecationHandling();

    expect($call)->toThrow(ErrorException::class, "passing a Socialite user to {$method} is deprecated");
})->with([
    'the lookup' => [
        fn () => app(ResolveSocialIdentity::class)->execute(SocialProvider::GOOGLE, legacyGoogleUser(), 'web'),
        ResolveSocialIdentity::class . '::execute()',
    ],
    'the link' => [
        fn () => app(CreateSocialAccountAction::class)->execute(User::factory()->create(), SocialProvider::GOOGLE, legacyGoogleUser()),
        CreateSocialAccountAction::class . '::execute()',
    ],
    'the sign-up' => [
        fn () => app(ProvisionSocialUser::class)->create(legacyGoogleUser(), 'kojo@example.com', 'web'),
        ProvisionSocialUser::class . '::create()',
    ],
]);
