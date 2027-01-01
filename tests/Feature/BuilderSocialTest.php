<?php

declare(strict_types=1);

use Simtabi\Laranail\AuthKit\Support\AuthKit;
use Simtabi\Laranail\AuthKit\Social\Support\SocialSetup;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

trait BuilderSocialEnvironment
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        AuthKit::configure()->social(static fn (SocialSetup $social) => $social
            ->provider(SocialProvider::GITHUB, clientId: 'app-id', clientSecret: TestCredentials::secret('github'), redirect: 'https://app.example/callback')
            ->provider(SocialProvider::LINKEDIN, clientId: 'linked-id', clientSecret: TestCredentials::secret('linkedin'))
            ->linkByVerifiedEmail(false)
            ->registrationGuards('partner')
            ->afterLogin('/home'));
    }
}

uses(BuilderSocialEnvironment::class);

it('offers exactly the providers the chain names', function (): void {
    expect(config('laranail.authkit-social-login.providers'))->toBe(['github', 'linkedin'])
        ->and(config('laranail.authkit-social-login.linking.by_verified_email'))->toBeFalse()
        ->and(config('laranail.authkit-social-login.registration.guards'))->toBe(['partner'])
        ->and(config('laranail.authkit-social-login.web.after_login'))->toBe('/home');
});

it('hands the credentials to Socialite under the driver it uses', function (): void {
    expect(config('services.github.client_id'))->toBe('app-id')
        ->and(config('services.github.client_secret'))->toBe(TestCredentials::secret('github'))
        ->and(config('services.github.redirect'))->toBe('https://app.example/callback')
        ->and(config('services.linkedin-openid.client_id'))->toBe('linked-id')
        ->and(config('services.github.scopes'))->not->toBeNull();
});
