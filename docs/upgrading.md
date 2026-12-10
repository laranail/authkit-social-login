# Upgrading

## API social sign-in requires a `state` and `binding`

**Breaking, for API clients.** With `api.enabled` on, `POST /api/auth/social/{provider}/callback`
now requires the `state` and `binding` that `GET /api/auth/social/{provider}/redirect` issued, and
refuses a `code` that arrives without them. A client that posts only `code` gets a 422 naming the
missing fields. The browser flow is unchanged.

### What to change in the client

1. Call the redirect endpoint as before. Its `data` now holds `url`, `state` and `binding`. Keep
   `state` and `binding` in memory for this attempt only; never write `binding` to a URL, a log or
   persistent storage.
2. Open `url` as before.
3. When the provider redirects back, read `code` **and** `state` from the redirect URI. If that
   `state` differs from the one in step 1, stop: it is not your sign-in.
4. Post `{"code": ..., "state": ..., "binding": ...}` to the callback within ten minutes. Each attempt
   works once; start a new one to retry.

A client that cannot change yet can keep working while it is updated, at a cost:

```dotenv
AUTHKIT_SOCIAL_API_REQUIRE_BINDING=false
```

That restores the old exchange and **removes the API's protection against login CSRF and against the
replay of a leaked authorization code**. Set it back to `true` (or delete the line) as soon as every
client sends the binding.

### What to change on the server

- Behind more than one application server, attempts must live in a cache store they all share. Set
  `AUTHKIT_SOCIAL_API_BINDING_STORE` to one (Redis, Memcached, database) if the default is per-server,
  such as `file` or `array`; otherwise a callback landing on another server is refused.
- Nothing to republish: a config published before this release has no `api.binding` block, and the
  package reads the shipped defaults (required, ten minutes, the default store, PKCE for Google,
  GitHub and X).
- Google, GitHub and X are now asked for PKCE on the API. If a provider app is configured to refuse
  PKCE, remove its slug from `api.pkce` in the published config.
- A subclass of `AbstractApiSocialController` that overrides `redirect()` must now take a
  `StatelessSocialRedirectInterface` (the leg moved into that action) and pass the guard. A subclass of
  `StatelessSocialCallback` that overrides the constructor must also pass `ApiSignInAttempts` and the
  `Request`.

### Why

The API called Socialite's `stateless()`, which drops the session-bound `state` check, and put
nothing in its place. The callback therefore exchanged any code it was given: an attacker could sign
a victim's client into the attacker's account (login CSRF), and a code that leaked could be redeemed
by whoever held it. The binding gives an API client what the cookie session gives a browser. See
[Social sign-in without a session](social-login.md#the-state-and-binding).

As a side effect, X sign-in over the API now works: X's driver keeps its PKCE verifier in a session
and failed before returning a URL when there was none. Apple's redirect now carries the nonce its
callback checks, which the stateless exchange had no way to supply.

## `web.enabled` is replaced by the `social-login` feature

**Breaking.** `laranail.authkit-social-login.web.enabled` and its `AUTHKIT_SOCIAL_WEB_ENABLED`
environment variable are **removed**. The browser surface — provider buttons, sign-in routes and
connected-account management — is now switched on by declaring a feature on AuthKit's own list.

### What to change

Add the feature to `config/laranail/authkit.php`:

```php
'fortify' => [
    'features' => [
        // ...everything already there
        \Simtabi\Laranail\AuthKit\Support\AuthKit::SOCIAL_LOGIN,
    ],
],
```

Then delete `AUTHKIT_SOCIAL_WEB_ENABLED` from `.env` and `.env.example`, and remove the
`web.enabled` key from a published `config/laranail/authkit-social-login.php`. A stale key is
inert rather than harmful — nothing reads it — but it will mislead the next person.

Clear the configuration cache afterwards: `php artisan config:clear`.

### What does not change

- `enabled` still turns the whole package off, API included. It is a wider scope than this feature.
- `api.enabled` still gates the session-less API routes on its own. The feature is the browser
  surface only.
- Every other key under `web` — `guard`, `prefix`, `route_name_prefix`, `middleware`,
  `after_login`, `failed_redirect`, `routes_mode` — is unchanged. They describe *how* the surface
  mounts once it is on.

### Why

`web.enabled` was a second switch that could disagree with the first. An application could have the
package enabled, providers configured and credentials set, and still see nothing, because a flag in
a different file said no — and the failure was silent, since the buttons component renders an empty
list as no markup. The feature list is where an application already declares what it wants from
AuthKit, so social login is declared there too, once.

The identifier lives in `laranail/authkit` rather than in this package because the packages that
must agree on the name cannot see each other: the preset only *suggests* this package, and this
package cannot reach into the preset's enum. `AuthKit::hasFeature()` was written for exactly that
problem and nothing had used it for social login.

**This is an opt-in change in the unsafe direction**, so read it as such: after upgrading, a
deployment that does not declare the feature loses its social sign-in buttons. That is deliberate —
the alternative was defaulting it on, which would have reintroduced the second switch this change
exists to remove.

---

[← Docs index](../README.md#documentation)
