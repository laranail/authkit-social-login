# Configuration

Package settings live under `laranail.authkit-social-login`, in `config/laranail/authkit-social-login.php`.
The bare `authkit-social-login` key is a deprecated fallback (see [installation](installation.md#publish-the-config)).
Publish them with:

```bash
php artisan vendor:publish --tag=laranail::authkit-social-login-config
```

## From AuthKit's chain

`social()` on `AuthKit::configure()` sets this config from a provider's `register()`. Anything not
named keeps its configured value.

```php
AuthKit::configure()
    ->features(Feature::Registration, Feature::SocialLogin)
    ->social(fn (SocialSetup $social) => $social
        ->provider(SocialProvider::GITHUB, clientId: $id, clientSecret: $secret, redirect: $callback)
        ->linkByVerifiedEmail(false)
        ->afterLogin('/home'));
```

Social sign-in is an AuthKit feature, and `features()` takes the whole list: name every feature you
use. The providers named on the chain replace the `providers` list. Also: `registrationGuards()`,
`guard()`, `prefix()`, `routeNames()`, `middleware()`, `failedRedirect()`, `usingPublishedRoutes()`,
`api()` and `disable()`.

## Main settings

| Key | Type | Default | Purpose |
|---|---|---|---|
| `enabled` | bool | `true` | Enables social package behavior. |
| `providers` | string array | `['google']` | Provider slugs shown by the button component. |
| `ui` | array | `[]` | Per-provider button label, icon, CSS class, and ordering overrides. |
| `api.enabled` | bool | `false` | Registers the session-less API social sign-in endpoints. |
| `api.binding.required` | bool | `true` | Requires each API callback to bring back the `state` and `binding` its redirect issued. `false` removes the API's login-CSRF and code-replay protection; see [Social sign-in without a session](social-login.md#turning-the-binding-off). |
| `api.binding.ttl` | int | `600` | Seconds an API sign-in attempt stays redeemable. Capped at 600. |
| `api.binding.store` | ?string | `null` | Cache store holding API sign-in attempts; `null` is the default store. Must be shared by every application server. |
| `api.pkce` | string array | `['google', 'github', 'x']` | Providers also asked for PKCE (S256) on the API. |
| `registration.guards` | string array | `[]` | Guards besides the primary one where a first provider sign-in may create an account. |
| `linking.trust_unverified_accounts` | bool | `false` | Link by address to a model without `MustVerifyEmail` whose `email_verified_at` is empty. |
| `unlink.confirm_unrecorded_password` | bool | `true` | Removing a provider asks for the password when nothing records whether one was chosen. |
| `unlink.trust_password_column` | bool | `false` | Deprecated, removed in 1.0. Read only for an account with no recorded password origin; see [connected accounts](connected-accounts.md). |

Laravel merges a published file over the shipped one a top-level key at a time, so a file published
before `api.binding` existed has an `api` block without it. The package then falls back to the shipped
defaults: the binding is required, for ten minutes, in the default store, with PKCE for Google, GitHub
and X.

## Web routes

The browser surface — the provider buttons, the sign-in routes and connected-account management —
is switched on by declaring the `social-login` feature on AuthKit's own list, not by a key in this
file:

```php
// config/laranail/authkit.php
'fortify' => [
    'features' => [
        // ...
        \Simtabi\Laranail\AuthKit\Support\AuthKit::SOCIAL_LOGIN,
    ],
],
```

Without it the buttons render nothing and the browser routes are not mounted, however this file is
configured. The keys below describe *how* that surface is mounted once it is on. The package-wide
`enabled` key and the separate `api.enabled` key are unaffected: `enabled` turns the whole package
off, and the API routes have their own switch.

| Key | Type | Default | Purpose |
|---|---|---|---|
| `web.guard` | string | `web` | Standalone authentication guard. |
| `web.prefix` | string | `auth` | Standalone URL prefix. |
| `web.route_name_prefix` | string | `laranail-social.` | Standalone route-name prefix. |
| `web.middleware` | string array | `['web']` | Middleware for standalone routes. |
| `web.after_login` | string | `/dashboard` | Successful sign-in destination. |
| `web.failed_redirect` | string | `/login` | Failed sign-in destination. |
| `web.routes_mode` | string | `package` | Use package routes or load a published route file (`published`). |
| `web.throttle_per_minute` | int | `60` | Browser sign-in redirects and callbacks per address each minute. |
| `web.pkce` | string array | `['google', 'github', 'x']` | Providers asked for PKCE (S256) on the browser sign-in and connect flows. |

When `authkit-preset` is installed and configured, the social routes inherit its route mounts,
guards, middleware, and route-name prefixes. These settings apply when the social package runs
independently.

## Provider configuration

Each provider block carries its Socialite credentials and supported scopes. Credentials are read
from the existing `AUTHKIT_<PROVIDER>_*` environment variables and copied into Laravel's
`services.*` config for Socialite. The installer can select providers and append callback URLs to
`.env`:

```bash
php artisan laranail::authkit-social-login.install --social=google --social=apple
```

See [social login](social-login.md) for all supported providers, credential names, and callback
requirements.

## Overriding

`mergeConfigFrom` provides defaults beneath the application's published config. Edit the published
file to override settings. Laravel's config merge is shallow, so replace nested arrays such as
`web` or `ui` as a whole when customizing them.

## Linking

`linking.by_verified_email` (default `true`) lets a provider that proved an address sign into the
account holding it. Set `false` and that sign-in fails; the holder connects the provider after
signing in their usual way.

`linking.implicit_on_callback` (`AUTHKIT_SOCIAL_IMPLICIT_LINKING`) decides whether finishing a
provider callback may attach an unlinked identity to whoever is signed in. It is **false**, and
deprecated: connecting a provider deliberately goes through AuthKit's identity linking. See
[Social login](social-login.md#connecting-a-provider-deliberately).

---

[← Docs index](../README.md#documentation)
