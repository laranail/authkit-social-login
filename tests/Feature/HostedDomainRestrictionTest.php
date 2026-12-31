<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;

// Google's `hd` parameter only preselects an account on Google's page: the person can change it, or
// open the URL without it. A Workspace restriction holds only if the `hd` claim is checked.

function hostedIdentity(?string $domain): ExternalIdentity
{
    return new ExternalIdentity(
        id: 'hosted-google',
        email: 'ama@example.com',
        name: 'Ama',
        claims: array_filter(['email_verified' => true, 'hd' => $domain]),
    );
}

function resolveHosted(?string $domain): ?Illuminate\Contracts\Auth\Authenticatable
{
    return app(ResolveSocialIdentityInterface::class)->execute(SocialProvider::GOOGLE, hostedIdentity($domain), 'web');
}

beforeEach(function (): void {
    config()->set('laranail.authkit-social-login.google.with', ['hd' => 'example.com']);
});

it('refuses a Google account outside the configured Workspace domain', function (?string $domain): void {
    expect(resolveHosted($domain))->toBeNull()
        ->and(User::query()->count())->toBe(0)
        ->and(Social::query()->count())->toBe(0);
})->with(['a personal account' => [null], 'another domain' => ['elsewhere.test']]);

it('refuses a linked account that has left the domain', function (): void {
    $user = User::factory()->create(['email' => 'ama@example.com']);
    Social::query()->create(['socialable_type' => $user::class, 'socialable_id' => $user->getKey(), 'provider' => 'google', 'provider_id' => 'hosted-google']);

    expect(resolveHosted('elsewhere.test'))->toBeNull();
});

it('admits an account of the configured domain', function (): void {
    expect(resolveHosted('Example.com'))->not->toBeNull();
});

it('admits any Workspace account, and no personal one, for hd=*', function (): void {
    config()->set('laranail.authkit-social-login.google.with', ['hd' => '*']);

    expect(resolveHosted(null))->toBeNull()
        ->and(resolveHosted('elsewhere.test'))->not->toBeNull();
});

it('restricts nothing when no domain is configured', function (): void {
    config()->set('laranail.authkit-social-login.google.with', []);

    expect(resolveHosted(null))->not->toBeNull();
});
