<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Providers;

use Closure;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Simtabi\Laranail\Package\Tools\Package;
use Simtabi\Laranail\AuthKit\Social\Actions;
use Simtabi\Laranail\AuthKit\Social\Services;
use Simtabi\Laranail\AuthKit\Support\AuthKit;
use Simtabi\Laranail\AuthKit\Social\Contracts;
use SocialiteProviders\Apple\AppleExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;
use Simtabi\Laranail\AuthKit\Support\AuthKitBuilder;
use Simtabi\Laranail\AuthKit\Social\Support\SocialSetup;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\SocialConfig;
use Simtabi\Laranail\AuthKit\Social\Support\SocialWebRoutes;
use Simtabi\Laranail\Package\Tools\Providers\PackageServiceProvider;
use Simtabi\Laranail\AuthKit\Social\Commands\InstallSocialLoginCommand;
use Simtabi\Laranail\AuthKit\Contracts\IdentityProviderRegistryInterface;

/**
 * Social login for laranail/authkit.
 *
 * Everything here moved out of AuthKitServiceProvider when social login left the core. Extends the
 * core through its published seams and never edits it. Every public name is vendor-scoped: the
 * config key is laranail.authkit-social-login and publish tags are laranail::authkit-social-login-*, because
 * Laravel keeps these in flat global maps where a second package claiming the same key silently
 * replaces the first.
 *
 * THE ENABLED GATE DEFAULTS TRUE HERE, unlike its sibling packages. authkit-sso, -ldap, -oauth and
 * -tenancy default false because they are inert placeholders. This package took over behaviour the
 * core used to provide, so an application upgrading across the extraction already has social login
 * configured and in use -- defaulting false would switch it off during a routine `composer update`
 * with no error anywhere.
 */
class SocialServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laranail/authkit-social-login')
            ->publish(
                paths: ['lang' => lang_path('vendor/laranail/authkit-social-login')],
                tag: 'laranail::authkit-social-login-translations',
            )
            /*
             * Merged at laranail.authkit-social-login and published to config/laranail/authkit-social-login.php
             * under laranail::authkit-social-login-config. Until 2026-10 this was a literal
             * mergeConfigFrom() at the bare `authkit-social-login` key, published to
             * config/authkit-social-login.php; a config an application published there is still read,
             * deprecated, through SocialConfig.
             */
            ->hasConfigFile('authkit-social-login')
            /*
             * The core published this same tag until the extraction. It drops it in the same change,
             * so exactly one package owns it -- NamingConventionTest cannot catch a duplicate,
             * because it only rejects tags missing the laranail:: prefix.
             */
            ->publish(
                paths: ['database/migrations/social' => database_path(path: 'migrations')],
                tag: 'laranail::authkit-social-login-migrations',
            )
            ->publish(
                paths: ['routes/web.php' => base_path(path: 'routes/laranail-authkit-social-login-web.php')],
                tag: 'laranail::authkit-social-login-routes',
            );
    }

    public function packageRegistered(): void
    {
        // `->social(...)` in AuthKit's chain: providers, linking, paths and the rest of this config.
        AuthKitBuilder::macro('social', function (Closure $social): AuthKitBuilder {
            /** @var AuthKitBuilder $this */
            $social(app(SocialSetup::class));

            return $this;
        });

        $this->app->bind(abstract: Contracts\SocialRedirectActionInterface::class, concrete: Actions\SocialRedirectAction::class);
        $this->app->bind(abstract: Contracts\SocialCallbackActionInterface::class, concrete: Actions\SocialCallbackAction::class);
        $this->app->bind(abstract: Contracts\CreateSocialAccountActionInterface::class, concrete: Actions\CreateSocialAccountAction::class);
        $this->app->bind(abstract: Contracts\ConnectSocialAccountInterface::class, concrete: Actions\ConnectSocialAccount::class);
        $this->app->bind(abstract: Contracts\ResolveSocialIdentityInterface::class, concrete: Actions\ResolveSocialIdentity::class);
        $this->app->bind(abstract: Contracts\ProvisionSocialUserInterface::class, concrete: Actions\ProvisionSocialUser::class);
    }

    public function packageBooted(): void
    {
        $this->loadTranslationsFrom($this->packagePath('lang'), 'laranail/authkit-social-login');

        $this->loadViewsFrom($this->packagePath('resources/views'), 'laranail/authkit-social-login');
        Blade::anonymousComponentPath($this->packagePath('resources/views/components'), 'laranail-authkit-social-login');

        if ($this->app->runningInConsole()) {
            $this->commands([InstallSocialLoginCommand::class]);
        }

        SocialConfig::reportLegacyKey();

        // Before the `enabled` gate: the drivers are Socialite's, and are kept whoever calls them.
        Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, \Simtabi\Laranail\AuthKit\Social\Listeners\ForgetStaleSocialiteDrivers::class);

        // Before the `enabled` gate: identities linked while social login was on still sign their
        // owner in if it is turned back on, so a claim removes them whatever the switch says now.
        Event::listen(\Simtabi\Laranail\AuthKit\Events\AccountClaimed::class, \Simtabi\Laranail\AuthKit\Social\Listeners\RemoveLinkedIdentities::class);
        Event::listen(\Simtabi\Laranail\AuthKit\Events\AccountDeleting::class, \Simtabi\Laranail\AuthKit\Social\Listeners\RemoveLinkedIdentities::class);

        // `default: true` matches the shipped config. Reading false when the key is absent would
        // disable social login for anyone who has not published the config file.
        if (! SocialConfig::get('enabled', true)) {
            return;
        }

        $this->app->bind(
            abstract: Contracts\StatelessSocialRedirectInterface::class,
            concrete: Actions\StatelessSocialRedirect::class,
        );

        $this->app->bind(
            abstract: Contracts\StatelessSocialCallbackInterface::class,
            concrete: Actions\StatelessSocialCallback::class,
        );

        $this->app->bind(
            abstract: Contracts\UnlinkSocialAccountInterface::class,
            concrete: Actions\UnlinkSocialAccount::class,
        );

        $this->registerConnectRateLimiter();

        if (AuthKit::socialLoginEnabled()
            && SocialConfig::get('web.routes_mode', 'package') === 'package') {
            $this->loadRoutesFrom($this->packagePath('routes/web.php'));
        }

        $this->loadRoutesFrom($this->packagePath('routes/api.php'));

        $this->publishProviderCredentials();
        $this->registerGitHubProvider();
        $this->registerGitLabProvider();
        $this->registerBitbucketProvider();
        $this->registerMicrosoftProvider();
        $this->registerPayPalProvider();
        $this->registerAppleProvider();
        $this->registerContributedProviders();
    }

    /**
     * Strict per-account throttle for starting a deliberate connect.
     *
     * The connect start endpoint asks for a password confirmation, so it must not become an
     * unlimited password oracle for a stolen session. Keyed on the signed-in account's class and
     * identifier (falling back to the client address only when there is no user), so two guards'
     * accounts with the same id do not share a budget, with its own counter so it cannot collide
     * with the package's other routes or Laravel's per-IP `throttle` budgets.
     */
    private function registerConnectRateLimiter(): void
    {
        $limiter = $this->app->make(\Illuminate\Cache\RateLimiter::class);

        // The browser sign-in pair is open to guests; generous, so people sharing an address are not
        // turned away.
        $limiter->for(
            SocialWebRoutes::SIGN_IN_THROTTLE,
            static fn (\Illuminate\Http\Request $request): \Illuminate\Cache\RateLimiting\Limit => \Illuminate\Cache\RateLimiting\Limit::perMinute((int) SocialConfig::get('web.throttle_per_minute', 60))
                ->by((string) $request->ip()),
        );

        $limiter->for(
            SocialWebRoutes::CONNECT_THROTTLE,
            static fn (\Illuminate\Http\Request $request): \Illuminate\Cache\RateLimiting\Limit => \Illuminate\Cache\RateLimiting\Limit::perMinute(5)
                ->by(SocialWebRoutes::CONNECT_THROTTLE . ':' . ($request->user() instanceof \Illuminate\Contracts\Auth\Authenticatable
                    ? $request->user()::class . ':' . $request->user()->getAuthIdentifier()
                    : $request->ip())),
        );
    }

    /**
     * Socialite reads credentials from Laravel's own `services.*`, not from this package's config,
     * so each provider block is copied across.
     *
     * This was called registerConfig() in the core -- a generic name for a social-only method, which
     * is exactly why it was easy to leave behind during the extraction.
     */
    private function publishProviderCredentials(): void
    {
        foreach (SocialConfig::get(default: []) as $slug => $providerConfig) {
            if ($slug === 'enabled' || ! is_array(value: $providerConfig)) {
                continue;
            }

            // Published under the *driver* key, which is not always the slug. Socialite reads
            // services.linkedin-openid for the OpenID LinkedIn driver, so publishing our
            // `linkedin` block to services.linkedin would leave the driver we actually use with
            // no credentials at all.
            $driver = SocialProvider::tryFrom($slug)?->driver() ?? $slug;

            config()->set(key: "services.{$driver}", value: $providerConfig);
        }
    }

    private function registerGitHubProvider(): void
    {
        Event::listen(
            events: SocialiteWasCalled::class,
            listener: function (SocialiteWasCalled $event): void {
                $event->extendSocialite(
                    providerName: 'github',
                    providerClass: Services\GitHubSocialProvider::class,
                );
            },
        );
    }

    private function registerGitLabProvider(): void
    {
        Event::listen(
            events: SocialiteWasCalled::class,
            listener: function (SocialiteWasCalled $event): void {
                $event->extendSocialite(
                    providerName: 'gitlab',
                    providerClass: Services\GitLabSocialProvider::class,
                );
            },
        );
    }

    private function registerBitbucketProvider(): void
    {
        Event::listen(
            events: SocialiteWasCalled::class,
            listener: function (SocialiteWasCalled $event): void {
                $event->extendSocialite(
                    providerName: 'bitbucket',
                    providerClass: Services\BitbucketSocialProvider::class,
                );
            },
        );
    }

    private function registerMicrosoftProvider(): void
    {
        Event::listen(
            events: SocialiteWasCalled::class,
            listener: function (SocialiteWasCalled $event): void {
                $event->extendSocialite(
                    providerName: 'microsoft',
                    providerClass: Services\MicrosoftSocialProvider::class,
                );
            },
        );
    }

    private function registerPayPalProvider(): void
    {
        Event::listen(
            events: SocialiteWasCalled::class,
            listener: function (SocialiteWasCalled $event): void {
                $event->extendSocialite(
                    providerName: 'paypal',
                    providerClass: Services\PayPalSocialProvider::class,
                );
            },
        );
    }

    /**
     * Bind the Socialite driver of every provider contributed through the registry.
     *
     * Registering a provider with the registry and binding its Socialite driver were separate
     * steps, and nothing warned when the second was forgotten -- the slug resolved and then
     * Socialite threw at the callback. A provider that supplies a driverClass now needs one
     * registration.
     *
     * The listener reads the registry when the event fires rather than closing over it, so the
     * order in which sub-packages boot does not matter.
     *
     * SocialiteProviders dispatches SocialiteWasCalled exactly once, from its own app->booted()
     * callback -- not per driver resolution. A provider registered during any package's boot() is
     * therefore seen, and one registered after the application has finished booting is not. That is
     * the same constraint every SocialiteProviders package works under; register in boot().
     */
    private function registerContributedProviders(): void
    {
        Event::listen(
            events: SocialiteWasCalled::class,
            listener: function (SocialiteWasCalled $event): void {
                foreach (app(abstract: IdentityProviderRegistryInterface::class)->all() as $provider) {
                    if ($provider->driverClass !== null) {
                        $event->extendSocialite(
                            providerName: $provider->driver(),
                            providerClass: $provider->driverClass,
                        );
                    }
                }
            },
        );
    }

    /**
     * Apple ships its own Socialite extension, so this only wires the listener up.
     *
     * Registering it here rather than relying on the package's auto-discovery keeps every
     * driver this package owns visible in one place, and keeps the listener bound even when
     * the consuming application has disabled package discovery.
     */
    private function registerAppleProvider(): void
    {
        Event::listen(
            events: SocialiteWasCalled::class,
            listener: [AppleExtendSocialite::class, 'handle'],
        );
    }
}
