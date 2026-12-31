# Social login

`laranail/authkit-social-login` owns the browser social routes, callbacks, linked-account page, and
Blade button component. Configure which providers to expose, register each callback URL with its
provider, and render `<x-laranail-authkit-social-login::social-buttons />` in your login or
registration view. When used with `authkit-preset`, its login and registration views render that
component automatically and the package routes inherit the preset mounts. The social package can
also be installed and used on its own.

## Supported providers and setup

| Provider | Route value | Provider-console callback                            | Required environment prefix | Verification claim |
|----------|-------------|------------------------------------------------------|-----------------------------|--------------------|
| Google   | `google`    | `https://your-app.test/auth/social/google/callback`  | `AUTHKIT_GOOGLE_`          | `email_verified`   |
| Apple    | `apple`     | `https://your-app.test/auth/social/apple/callback`   | `AUTHKIT_APPLE_`           | `email_verified`   |
| X        | `x`         | `https://your-app.test/auth/social/x/callback`       | `AUTHKIT_X_`               | `confirmed_email`  |
| LinkedIn | `linkedin`  | `https://your-app.test/auth/social/linkedin/callback`| `AUTHKIT_LINKEDIN_`        | `email_verified`   |
| PayPal   | `paypal`    | `https://your-app.test/auth/social/paypal/callback`  | `AUTHKIT_PAYPAL_`          | `email_verified`   |
| GitHub | `github` | `https://your-app.test/auth/social/github/callback` | `AUTHKIT_GITHUB_` | Verified primary email from `/user/emails` |
| Facebook | `facebook` | `https://your-app.test/auth/social/facebook/callback` | `AUTHKIT_FACEBOOK_` | None; explicit linking only |
| GitLab | `gitlab` | `https://your-app.test/auth/social/gitlab/callback` | `AUTHKIT_GITLAB_` | `confirmed_at` on the API v4 user |
| Bitbucket | `bitbucket` | `https://your-app.test/auth/social/bitbucket/callback` | `AUTHKIT_BITBUCKET_` | Confirmed primary email from `/user/emails` |
| Slack | `slack` | `https://your-app.test/auth/social/slack/callback` | `AUTHKIT_SLACK_` | `email_verified` |
| Microsoft | `microsoft` | `https://your-app.test/auth/social/microsoft/callback` | `AUTHKIT_MICROSOFT_` | None; explicit linking only |

Google, Apple, LinkedIn, and PayPal use `email_verified`; X uses `confirmed_email`.
GitHub uses Socialite's verified primary email selection from `/user/emails` with the
`user:email` scope, exposed as an internal `email_verified` claim by the package adapter.
An absent or unverified primary email cannot create or email-match an account.
[GitHub documents the email endpoint and scope](https://docs.github.com/en/rest/users/emails#list-email-addresses-for-the-authenticated-user).

Facebook supports explicit linking and subsequent login by provider ID. Its returned email and
account-level `verified` field are never used to auto-link or provision users. Register or sign in
through an existing method, confirm your password, then connect Facebook from the social-account
page. Later Facebook sign-ins work even if Facebook omits the email address.

GitLab is read from REST API v4 (Socialite's own driver still asks for v3) with the `read_user`
scope, and an address counts as verified when the user's `confirmed_at` is set: GitLab keeps a changed
address apart, as unconfirmed, until it is confirmed. Set `AUTHKIT_GITLAB_HOST` for a self-managed
instance. Such an instance vouches for addresses only as far as its own email-confirmation setting, so
enable GitLab sign-in against one only when it requires confirmation.

Bitbucket uses Socialite's selection from `/user/emails`, which keeps only an address that is both
`is_primary` and `is_confirmed`, with the `email` scope. Slack signs in through Socialite's
`slack-openid` driver, whose userinfo carries `email_verified`; the route value stays `slack`, and its
credentials are published under `services.slack-openid`.

Microsoft (Entra ID and personal accounts) links explicitly, as Facebook does, and never by address.
Microsoft's own reference says the `email` claim "isn't guaranteed to be correct, and is mutable over
time" and is never to be used for authorization
([optional claims reference](https://learn.microsoft.com/en-us/entra/identity-platform/optional-claims-reference)):
a directory administrator can set any address on a user. The identity is the userinfo `sub`, which
Microsoft issues per application. `AUTHKIT_MICROSOFT_TENANT` is `common` by default (any account);
set `organizations`, `consumers`, or one directory's ID or domain to narrow it.

Create an OAuth application in the provider's developer console, add the exact callback URL used by your application, then set its credentials. Google, LinkedIn, and PayPal request OpenID, profile, and email scopes.

Apple has three requirements the others do not. Its `client_id` is the **Services ID**, not the App
ID. Its `client_secret` is not a static string but a short-lived ES256 JWT signed with the `.p8` key
from your developer account, which Apple caps at six months — generate it out of band and rotate it,
or Apple sign-in starts failing on a date nothing in your repository records. And because it requests
the `name` and `email` scopes, Apple replies with `response_mode=form_post`, so it **POSTs** the
callback: the route must accept POST and must not require a CSRF token. The package registers it
that way, and inherits the preset mount when used with `laranail/authkit-preset`.

Apple sends the user's name only on the **first** authorization and never again, and may return a
per-app relay address on `@privaterelay.appleid.com`. Apple verifies relay addresses, so they are
trusted; they simply will not match a local account, so in practice they provision rather than link. X requests `users.read`, `users.email`, and `tweet.read`, and returns `confirmed_email` only when "Request email from users" is enabled on the app in X's developer dashboard — without it the address is absent and no X login can link. LinkedIn authenticates through Socialite's `linkedin-openid` driver, not the legacy `linkedin` one, which returns no verification claim at all; the route value stays `linkedin` because it is stored data. Provider approval, app mode, and email-access requirements remain provider-specific.

```env
AUTHKIT_GOOGLE_CLIENT_ID=
AUTHKIT_GOOGLE_CLIENT_SECRET=
AUTHKIT_GOOGLE_REDIRECT="${APP_URL}/auth/social/google/callback"
```

Replace `GOOGLE` with `APPLE`, `X`, `LINKEDIN`, `PAYPAL`, `GITHUB`, `FACEBOOK`, `GITLAB`, `BITBUCKET`, `SLACK` or `MICROSOFT` for the other providers. PayPal is sandboxed by default; set `AUTHKIT_PAYPAL_SANDBOX_MODE=false` only when both the callback and credentials are production values. Clear Laravel's configuration cache after changing environment values.

### GitHub and Facebook setup

```sh
php artisan laranail::authkit-social-login.install --social=github --social=facebook --no-interaction
```

Fill in `AUTHKIT_GITHUB_CLIENT_ID`, `AUTHKIT_GITHUB_CLIENT_SECRET`, and `AUTHKIT_GITHUB_REDIRECT`,
and the corresponding `AUTHKIT_FACEBOOK_*` variables. Keep GitHub's `user:email` scope and
Facebook's `email` scope in the published config. The installer selects both providers and adds
missing environment placeholders; it does not create apps at either provider.

Register the login callback and the separate connect callback with each provider:

| Provider | Login callback | Connect callback |
| --- | --- | --- |
| GitHub | `/auth/social/github/callback` | `/auth/social/github/connect/callback` |
| Facebook | `/auth/social/facebook/callback` | `/auth/social/facebook/connect/callback` |

Use absolute HTTPS URLs for your deployment and adjust the prefix for custom mounts. GitHub's
OAuth app callback settings must allow both URLs; see its
[redirect URL rules](https://docs.github.com/en/apps/oauth-apps/building-oauth-apps/authorizing-oauth-apps#redirect-urls).
In Meta's app dashboard, configure Facebook Login, the email permission, and both valid OAuth
redirect URIs. App mode and provider approval determine who can use the app. For API clients,
configure the login redirect URI to a location the client can receive and keep it identical
through the code exchange.

Facebook login requires a previously linked identity. Unlinked identities receive the same
generic sign-in failure as other rejected social logins. Cancelled authorization, rejected codes,
and invalid state cannot sign a user in or create a link. Facebook Limited Login token exchange
is outside this package's authorization-code API.

## Routes, controllers, and persistence

Publish the social migration before enabling a provider:

```bash
php artisan vendor:publish --tag=laranail::authkit-social-login-migrations
php artisan migrate
```

The migration creates a polymorphic `socials` table and enforces uniqueness for the provider/provider-user-ID pair. It stores the provider profile fields and access, refresh, and expiry values returned by Socialite. Treat those tokens as sensitive data: restrict database access and do not expose the model directly in an API response.

To reach a user's linked identities as `$user->socials`, add the relation to every authenticatable
model that can own one. The package itself never calls it: it queries the `socials` table by
`socialable_type` and `socialable_id`, so sign-in works without it.

```php
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Simtabi\Laranail\AuthKit\Social\Models\Social;

public function socials(): MorphMany
{
    return $this->morphMany(Social::class, 'socialable');
}
```

The package registers the redirect, callback, and connected-account routes. Standalone route prefix,
guard, middleware, and names are configured under `web` in `laranail.authkit-social-login`; when
the preset is installed these values come from the preset's mounts. The social button component
renders configured providers that have a client ID, and can be customized through the `ui` config.

Publish routes with `laranail::authkit-social-login-routes` and set
`AUTHKIT_SOCIAL_ROUTES_MODE=published` when you want to own the route file. The callback accepts
both GET and POST and bypasses CSRF validation for OAuth provider callbacks.

## Identity resolution and account-linking safety

`ResolveSocialIdentity` takes an `ExternalIdentity`: the provider's identifier for the person, the
address, name, avatar, the OAuth tokens where the protocol has them, and the claims the provider
sent. The callbacks build one from the Socialite user with `ExternalIdentity::fromSocialite()`, and
refuse a provider answer that names no one. See [Identities from other protocols](#identities-from-other-protocols).

It uses the following order:

1. An existing provider/provider-ID record signs its owner in — **but only when nobody is already
   signed in**. Finishing a callback while authenticated as a different account is refused: the
   session is never switched to the identity's owner, and the identity is never transferred.
   Its token metadata is refreshed only on an accepted callback.
2. An unlinked identity is **not** attached to whoever happens to be signed in, and with the
   deprecated `linking.implicit_on_callback` turned on, still not to an account whose address is
   unverified. Being signed in is
   not consent to add a permanent new way into an account — see
   [Connecting a provider deliberately](#connecting-a-provider-deliberately) below.
3. For a guest, a matching local email is linked only when the provider asserted it verified that address.
   When the local account's own address was never verified, the provider's claim is the first proof
   of the mailbox, so AuthKit claims the account before the link is made: its password, passkeys,
   second factor, sessions, tokens and every other linked provider are removed, as a password reset
   would remove them. Whoever registered the account need not be the person signing in now. See
   AuthKit's *Pre-registered accounts* page. This needs the user model to implement
   `MustVerifyEmail`. A model that does not is never claimed: when it has an empty
   `email_verified_at` it is not linked at all (`linking.trust_unverified_accounts` turns that off),
   and when it has no such column nothing tells a proven address from an unproven one, so do not rely
   on matching by email there. No link is written for an account that is disabled or has a second
   factor enrolled; its holder connects the provider once signed in.
4. A guest with a trusted verified email and no local account, on the primary guard or one listed in
   `registration.guards` (or whose authkit-preset mount has `registration => true`), gets a new local account, marked verified, plus a social record -- when AuthKit's registration policy allows a provider sign-up. With `laranail.authkit.registration.enabled` false, or `registration.providers` false, no account is created and the callback fails like any other, so the answer does not say that no account holds the address. Existing accounts still sign in. See [AuthKit's registration policy](https://github.com/laranail/authkit/blob/main/docs/registration.md#who-may-register).
   The account is created by `ProvisionSocialUserInterface`, then linked, then announced with
   Laravel's `Registered` and AuthKit's `UserRegistered`, as the password form announces a
   registration. See [Provisioning the account](#provisioning-the-account).
5. A missing email, an unverified email, or an existing matching account without a verification claim fails the callback; it never silently links the account. An unrecognised provider slug returns a 404.

Trust is declared per provider on the `SocialProvider` enum: `assertsEmailVerified()` says whether a provider asserts verification at all, and `hasVerifiedEmail()` reads that provider's own claim out of the raw payload. Both matches are exhaustive, so adding a case forces an explicit decision rather than inheriting one. `hasVerifiedEmail()` also returns `false` immediately when `assertsEmailVerified()` does, so a provider that asserts nothing cannot link on a claim even if its payload carries one — the two answers are made to agree rather than merely expected to. A case that asserts nothing therefore never reaches the claim match, and only a case claiming to verify must declare a claim shape. This is what keeps a provider's email claim from becoming an account-takeover path.

### Restricting Google to one Workspace domain

```php
'google' => [
    // ...
    'with' => ['hd' => 'example.com'],
],
```

Google uses the parameter to preselect an account, which the person can change. The restriction is
held on the way back: a sign-in or connect is refused unless Google's `hd` claim matches. `*` admits
any Workspace account and no personal one.

### Guards

An identity belongs to one account. A callback is refused when its guard's user provider does not
load that account, so an identity linked to a user never signs in an administrator who has the same
key.

### Long-running workers

Socialite keeps one driver per provider for the life of the process, and a driver remembers the
person it resolved. After each request this package drops a driver that resolved somebody or holds
that request, so configure a driver where you use it rather than once at boot.

### Deleted accounts

Identities are removed when AuthKit's `DeleteUserInterface` deletes the account. An account deleted
any other way raises no event; remove its `socials` rows yourself.

### An account with a second factor

A provider sign-in is a first factor, the way a password is. An account with a second factor
enrolled is not signed in on the provider alone:

- **In the browser**, the callback stores the pending sign-in under `AuthKit::TWO_FACTOR_PENDING`
  and redirects to the `two-factor.challenge` route, which authkit-preset registers, exactly as the
  preset's password login does. Without a challenge page the sign-in is refused with
  `second_factor_required`, and the user signs in with their password instead.
- **Over the API**, `StatelessSocialCallbackInterface::execute()` throws `SecondFactorRequired`, and
  the controller answers `202` with `status: mfa_required` and the same `data` the API password
  sign-in returns. The client answers it at `POST /api/auth/two-factor/challenge`, which issues the
  token.

The check runs before `handlePassed()`, so a subclass overriding that cannot sign in past it.
An identity that was not already linked is not linked by such a sign-in.

### Provisioning the account

The default `ProvisionSocialUser` creates an instance of the guard's user model with the provider's
name and verified address, `email_verified_at` set, and a random password nobody knows. An
application whose users table needs more binds its own:

```php
use App\Models\Member;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ProvisionSocialUserInterface;

final class ProvisionMember implements ProvisionSocialUserInterface
{
    public function create(ExternalIdentity $identity, string $email, string $guard): Authenticatable
    {
        $member = Member::create([
            'name'     => $identity->name ?? $email,
            'email'    => $email,
            'handle'   => Str::slug($identity->nickname ?? $identity->id),
            'password' => Hash::make(Str::random(32)),
        ]);
        $member->markEmailAsVerified();

        return $member;
    }
}

// in a service provider's register()
$this->app->bind(ProvisionSocialUserInterface::class, ProvisionMember::class);
```

It runs only once the registration policy allowed the sign-up and no account holds the address,
and the link and the events follow it, so it creates the account and nothing else. An account it
leaves unverified gets Laravel's verification email from the `Registered` listener, which is the
point of announcing it.

### Identities from other protocols

The lookup, the link (`CreateSocialAccountActionInterface`) and the sign-up
(`ProvisionSocialUserInterface`) all take an `ExternalIdentity`, never a Socialite user. Code that
receives a sign-in some other way, such as an OIDC claim set or a SAML assertion, builds one and passes
it through the same rules:

```php
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;

$identity = new ExternalIdentity(
    id: $assertion->nameId(),          // the provider's identifier for the person; never blank
    email: $assertion->attribute('email'),
    name: $assertion->attribute('displayName'),
    claims: $assertion->attributes(),  // what the provider's hasVerifiedEmail() reads
);

$user = app(ResolveSocialIdentityInterface::class)->execute($provider, $identity, 'web');
```

`$provider` is a `SocialIdentityProviderInterface`, and its `hasVerifiedEmail()` still decides whether
the address is trusted, now from `claims`. The OAuth tokens stay null where the protocol has none, and
the link is stored without them. A blank identifier is refused when the object is built, so no rule
further on ever sees one.

Until 0.4 the three contracts took a Socialite user. The default implementations still accept one,
convert it and raise an `E_USER_DEPRECATED` notice naming the method; that stops in 0.5. See
[upgrading](upgrading.md).

### Notices

Linking a provider to an existing account -- by connecting it, by a verified-address match, or
implicitly -- sends the account AuthKit's security notice for `IDENTITY_LINKED`, and removing one
sends `IDENTITY_UNLINKED`, through `SecurityNoticesInterface` and so under AuthKit's
`laranail.authkit.security_notices.enabled` setting. A provider that creates the account sends nothing, and neither
does signing in again with a provider already linked.

## Connecting a provider deliberately

Adding a sign-in method to an account you are already signed into is a different decision from
signing in with it, and it goes through AuthKit's `IdentityLinkingInterface`: a recently confirmed
credential, and a single-use attempt bound to the user, guard, provider and authentication context
that began it. See AuthKit's [identity linking](https://github.com/laranail/authkit/blob/main/docs/identity-linking.md).

That flow now ships here, as its own pair of routes behind `auth`:

| Route | Name | What it does |
|---|---|---|
| `POST /{prefix}/social/{provider}/connect` | `…social.connect` | CSRF-protected and throttled; refuses without a recently confirmed credential, issues a single-use attempt, redirects to the provider |
| `GET\|POST /{prefix}/social/{provider}/connect/callback` | `…social.connect.callback` | Spends the attempt, refuses an identity owned by another account, writes the link |

Intent is declared by reaching those endpoints. It is never inferred from being signed in while
reaching the guest sign-in pair, which is the distinction the old behaviour collapsed. The Social
Accounts page offers a **Connect** button for every configured provider that is not yet linked;
it submits a CSRF-protected POST form. The start route is throttled per account, and a repeated
wrong reauthentication password counts toward AuthKit's `AccountLockoutInterface`.

A credential is accepted only from the POST body (or from a fresh session confirmation), never
from the query string. A `?password=` parameter is ignored, so passwords stay out of URLs, logs
and browser history.

The connect callback is a **different endpoint** from the sign-in callback, so it is a different
`redirect_uri`. The package pins it on both legs — the provider records it on the authorize call
and checks it again on the token exchange — so you do not add a second redirect URI to your
provider configuration beyond this one.

Neither leg signs anybody in, and neither reads an email address. Refusals come back as a
validation error on the accounts page, carrying a reason from AuthKit's closed
`IdentityLinkFailure` enum rather than a message.

Put Laravel's `password.confirm` middleware on the connect route if you would rather an
unconfirmed user be sent to the confirmation page than shown the refusal; the service enforces the
same requirement either way, which is what covers token clients that have no session to redirect.
A token client posts the password in the request body; query-string passwords are not read.

### Token-authenticated clients

The start route checks CSRF on a request that has a session and not on one without, so a token
client needs no CSRF token unless its mount starts a session.

A client with no session gets the attempt token back from the start call and hands it in on the
callback as `link_token`, because there is no session to park it in. Everything else is identical.

`linking.implicit_on_callback` restores the old behaviour for an application that depends on it
while it migrates. It is **off by default and deprecated**:

```php
// config/laranail/authkit-social-login.php
'linking' => [
    'implicit_on_callback' => false,
],
```

Turning it on means any completed callback attaches that identity to the current session, with no
confirmation and nothing binding the callback to the request that started it. The switch exists so
nobody loses a working integration overnight, not because the behaviour is safe.

## Social sign-in without a session

A SPA or native client has no cookie session, so the browser flow does not apply. Enable
`AUTHKIT_SOCIAL_API_ENABLED=true` and two endpoints appear under the core's API prefix:

| Method and path                             | Purpose                                                           |
|---------------------------------------------|-------------------------------------------------------------------|
| `GET /api/auth/social/{provider}/redirect`  | Returns the URL to open, with a `state` and a `binding` to keep    |
| `POST /api/auth/social/{provider}/callback` | Takes the `code`, `state` and `binding`, returns an API token      |

The client opens the URL in a system browser or web view, the provider redirects back to the URI
registered for the app — a custom URL scheme for native, a page in the SPA — and the client posts the
`code` and `state` it received there, with the `binding` from the first response. The redirect URI
must match this package's `redirect` config, because the provider checks it again during the exchange.
Like the browser flow, the API redirect applies the provider block's configured `scopes` and `with`
parameters, including Google's `hd` domain and `prompt`, and both API legs resolve the driver by
provider slug.

```http
GET /api/auth/social/google/redirect

200 OK
Cache-Control: no-store, private
{"status": "ok", "data": {"url": "https://accounts.google.com/...&state=...", "state": "...", "binding": "..."}}
```

```http
POST /api/auth/social/google/callback
{"code": "<from the redirect URI>", "state": "<from the redirect URI>", "binding": "<from the first response>"}

200 OK
Cache-Control: no-store, private
{"status": "ok", "data": {"token": "..."}}
```

Post anything else the provider sent back with the code too, under the name it used. Apple sends the
person's name as a `user` object on the first sign-in only, and nowhere else, so a client that drops
it loses the name for good. The callback passes those fields on to the provider's driver; it never
passes the `binding`.

### The `state` and `binding`

A browser is protected from login CSRF by Socialite's `state`, kept in its cookie session. An API
client has none, so the first leg records the attempt in the cache instead and hands the client two
values:

- `state` is the value already in the URL. The provider echoes it on the redirect URI; post that one.
  Check that it equals the `state` you were given before you post, and stop if it does not: a
  redirect carrying a different `state` is someone else's sign-in.
- `binding` is a secret that proves this client started the attempt. Keep it in memory only, send it
  to the callback and nowhere else, and never put it in a URL or a log. The server keeps only its hash.

The callback is refused, with the same 422 as any failed sign-in, unless both match an attempt
started for the **same provider and guard** in the last ten minutes, and each attempt works **once**.
A wrong binding does not cancel the real attempt, since anyone who sees the URL sees its `state`. A
missing `state` or `binding` is a validation error naming the field.

This closes two attacks the old session-less exchange left open (RFC 9700, sections 2.1 and 4.7):

- **Login CSRF.** An attacker signs in at the provider as themselves and has a victim's client post
  that code; the victim ends up signed into the attacker's account. The attacker's code arrives with
  the attacker's `state`, which only the attacker's binding unlocks.
- **Replay of a leaked code.** A code read off a log or an intercepted redirect is useless without
  the binding, which never passes through the provider, and an attempt is spent before its code is
  exchanged.

Attempts live in the cache, so every application server must share one store: set
`AUTHKIT_SOCIAL_API_BINDING_STORE` to it if the default store is per-server. A start the client
abandons expires on its own.

### PKCE

Google, GitHub and X are also asked for PKCE (S256): the verifier stays in the attempt and goes to
the provider with the code, so a code is redeemable only beside the attempt that requested it. X
always uses PKCE. Apple binds its identity token to a nonce kept in the attempt in the same way.
Facebook, LinkedIn and PayPal get the `state` and binding but no PKCE; add a provider to `api.pkce`
once its app is configured to accept PKCE from a confidential client.

### Turning the binding off

```dotenv
AUTHKIT_SOCIAL_API_REQUIRE_BINDING=false
```

This restores the old exchange: the redirect returns only `url`, and the callback takes only `code`.
It **removes the API's protection against login CSRF and against the replay of a leaked code**, and
exists only for a client that cannot be updated in step with the server. Turn it back on once it can.

### Calling the callback action yourself

The controller hands the work to `StatelessSocialCallbackInterface`, bound to `StatelessSocialCallback`.
Its inputs are parameters, so it can be driven from anywhere, not only from an HTTP request:

```php
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialCallbackInput;
use Simtabi\Laranail\AuthKit\Social\Contracts\StatelessSocialCallbackInterface;

$token = app(StatelessSocialCallbackInterface::class)->execute(
    provider: SocialProvider::GOOGLE,
    guard: 'web',
    input: new StatelessSocialCallbackInput(code: $code, state: $state, binding: $binding),
);
```

It returns a `TokenResult`, or `null` for any refusal. It reads nothing from the framework request:
the provider's driver is given a request of its own holding the input's `code`, `state` and
`providerFields` -- what else the provider sent back, such as Apple's `user` -- so the binding never
reaches it. `providerFields` cannot hold a `code`, `state` or `binding`; the input refuses one.
`StatelessSocialCallbackInput::fromRequest()` builds the input from a validated callback request,
which is what the shipped controller does, and takes every other named field as a provider field.

### Drivers bound with `Socialite::extend()`

Socialite caches one driver per provider for the whole process. Both API legs work on a copy of it,
and when a leg is done they call `ApiSignInAttempts::detach()`, which points that copy at a blank
request: the attempt's session -- its `state`, any PKCE verifier, Apple's nonce -- and the
callback's `code` are not left on the driver. That matters for a driver of your own that keeps its
request in an object every copy shares, such as a decorator around another provider: a copy is
shallow, so without the detach the last attempt's session and code would stay on the shared object
for the next request in the same worker. A driver needs a `setRequest()` for either leg to use it.

### Why this takes a code, not an access token

The obvious shape is "the app signs in with the provider's SDK and posts the access token". That is
**deliberately not offered**, because it cannot be made safe with what the providers return:

- Socialite's `userFromToken()` calls the provider's userinfo endpoint, whose response carries the
  user's identity and **no audience claim**. There is nothing in it to compare against our client id.
- A token is therefore accepted purely because the provider says it is valid — including one minted
  for a **different application** by the same provider. Anyone who can obtain a token for their own
  app can present it and be signed in as that provider's user.
- Apple's identity token is the exception: a real JWT, whose audience `socialiteproviders/apple` 6.1,
  this package's floor, checks. Every other provider's token would be trusted on the provider's word.

The authorization-code flow has no such hole. This package performs the exchange with its own client
id and secret, and a code issued to another application fails it. That proves a code was issued to
*this application*; the `state` and binding above prove it was issued to *this client*.

Both endpoints run the **same** `ResolveSocialIdentity` as the browser flow, so the verification and
account-linking rules are decided in one place and the API can never grant what a browser could not.
A failure returns 422 with a deliberately unspecific message: saying whether an address was
unverified or already taken tells an unauthenticated caller which addresses have accounts.

When the provider cannot be reached, or answers the code exchange with a server error, the callback
returns **503** with `status: unavailable` instead: the account is not the problem, and the client
should retry. The browser callback sends the user back to sign in with the same retry message, and
the connect callback back to their linked accounts. Each case reports a
`SocialProviderUnavailableException`, naming the provider and keeping the network or HTTP error as
its cause, so the outage reaches your logs. A 4xx from the provider is still a failed sign-in.

## Adding a provider

The accepted route values are the `SocialProvider` enum cases. Adding a provider requires a package change: add its enum case with an arm in `assertsEmailVerified()` — always — and an arm in `hasVerifiedEmail()` naming the claim it reads, if it asserts verification; a provider that asserts nothing short-circuits before that match, so an arm there would never run, add its credentials, redirect, and scopes under `laranail.authkit-social-login`, and ensure Socialite has a driver for that key. First-party Socialite drivers work through the normal `services.<provider>` configuration; a third-party driver must be registered with Socialite's extension mechanism, as PayPal is. Add callback tests for an existing identity, a verified email, an unverified or missing email, and authenticated linking before exposing the new provider.

---

[← Docs index](../README.md#documentation)
