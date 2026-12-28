<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

/**
 * Applies a provider's configured `scopes` and `with` parameters to its driver.
 *
 * Every leg that talks to a provider reads them from this one place: the browser redirect and
 * callback, the API redirect and callback, and the connect flow. `with` is what carries Google's
 * `hd` domain hint and `prompt=select_account`; a leg that skipped it sent the user to a provider
 * page that ignored them. Keyed by the provider's slug, not its Socialite driver key, because the
 * configuration block is published under the slug -- LinkedIn and Slack resolve to different driver
 * keys.
 */
final class ProviderOptions
{
    public static function apply(object $driver, string $slug): void
    {
        $settings = SocialConfig::get($slug, []);

        if (! is_array($settings)) {
            return;
        }

        if (! empty($settings['scopes']) && is_array($settings['scopes']) && method_exists($driver, 'scopes')) {
            $driver->scopes($settings['scopes']);
        }

        if (! empty($settings['with']) && is_array($settings['with']) && method_exists($driver, 'with')) {
            $driver->with($settings['with']);
        }
    }
}
