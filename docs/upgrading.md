# Upgrading

## 0.5.x to 0.6.0: security fixes

**Breaking:** needs `laranail/authkit` `^0.7`; 0.6 is no longer supported. Read AuthKit's upgrading guide first.

- **`google.with.hd` is enforced.** A Google account without a matching `hd` claim is refused,
  including one already linked. `*` admits any Workspace account. Remove `hd` if you meant it as a
  hint only.
- **`Social` hides `token` and `refresh_token`** from `toArray()` and `toJson()`. Read the attribute,
  or call `makeVisible()` where you need it serialised.
- **One identity signs in only on a guard that loads its account.** If two guards share one account
  table, nothing changes.
- **A JSON browser callback** for an account with a second factor answers 202 `mfa_required` instead
  of 200 `passed`.
- **Additional guards take no sign-ups.** List each guard that should in `registration.guards`.
- **No link by address while a second factor is enrolled.** Those holders sign in and connect the
  provider from their account.
- **`email_verified_at` is read on models without `MustVerifyEmail`.** An account where it is empty
  is no longer linked by address. If your application never fills it and nobody can register in an
  address they do not hold, set `linking.trust_unverified_accounts` to `true`; otherwise implement
  `MustVerifyEmail`.
- **Disconnecting asks for the password** of an account that chose one. A published copy of the
  social accounts view needs a `password` field in the disconnect form. A JSON client gets 423
  `password_confirmation_required`. Published route files need
  `ConfirmPasswordBeforeUnlink` on the destroy route and `throttle:laranail-social-sign-in` on the
  sign-in pair.
- **A provider added to `web.pkce`** must accept PKCE from a confidential client.
- Identities of accounts deleted before this release are still stored. Find rows in `socials` whose
  account no longer exists and remove them, above all if your account keys can be reused.

## 0.4.x to 0.5.0: AuthKit `^0.6`

Needs `laranail/authkit` `^0.6` (was `^0.3`). Read AuthKit's upgrading guide for every release in
between first.

- Add `{"type": "vcs", "url": "https://github.com/laranail/otp.git"}` to your `repositories`, and run
  `php artisan migrate`.
- **The `password_set_at` column is no longer read.** AuthKit keeps that fact in
  [laranail/password](https://github.com/laranail/password). Install it and move the column's
  values across as AuthKit's guide shows, or nobody can remove their last linked provider.
- **Turn `unlink.trust_password_column` off.** An application that had the column ignored the
  switch; without recorded state the switch is read again, and it would let a provider-created
  account remove its only way to sign in.
- A subclass of `ProvisionSocialUser` that overrides the constructor passes on a new second
  parameter, `ChosenPasswordsInterface $chosenPasswords`. A replacement for
  `ProvisionSocialUserInterface` calls `ChosenPasswordsInterface::forget()` for each account it
  creates.
- AuthKit 0.6 holds API tokens to their abilities. Tokens issued after a social sign-in over the API
  carry `laranail.authkit.tokens.abilities`, so check that list in a published config.

## 0.4.x to 0.5.0: connecting a provider is a POST

- **`GET /{prefix}/social/{provider}/connect` is gone; the route is `POST`, CSRF-protected and
  limited to five starts a minute per account.** The route name is unchanged. Replace any link to it,
  including one in a published copy of the social accounts view, with a form:

  ```blade
  <form method="POST" action="{{ route('laranail-social.social.connect', ['provider' => 'google']) }}">
      @csrf
      <button type="submit">Connect</button>
  </form>
  ```

- **Send the password in the request body.** A `?password=` query parameter is ignored, as is a
  value that is not a string.
- **Failed passwords count toward AuthKit's account lockout**, and a locked account receives 429.
- **A subclass of `ConnectSocialAccount` that overrides the constructor** passes on two new last
  parameters, `AccountLockoutInterface $lockout` and the config `Repository $config`.

## 0.3.0 to 0.4.0: ExternalIdentity seams and wider token columns

- **`ResolveSocialIdentityInterface::execute()`, `CreateSocialAccountActionInterface::execute()` and
  `ProvisionSocialUserInterface::create()` take an `ExternalIdentity` where they took a Socialite
  user.** A class implementing one of them changes its signature: the parameter becomes
  `ExternalIdentity $identity`, and `$socialUser->getName()`, `getNickname()`, `getId()`,
  `getEmail()`, `getAvatar()`, `token`, `refreshToken`, `expiresIn` and `getRaw()` become
  `$identity->name`, `nickname`, `id`, `email`, `avatarUrl`, `token`, `refreshToken`, `expiresIn` and
  `claims`. The example under [Provisioning the account](social-login.md#provisioning-the-account)
  shows the new shape.
- **Code that calls one of them** builds the argument with
  `ExternalIdentity::fromSocialite($socialiteUser)`. The default implementations
  (`ResolveSocialIdentity`, `CreateSocialAccountAction`, `ProvisionSocialUser`) still accept a
  Socialite user, convert it and raise `E_USER_DEPRECATED` naming the method; they stop accepting
  one in 0.5. A call that names the argument `socialUser:` must rename it `identity:`.
- **A blank address, name, nickname or avatar from a provider now reads as missing.** An empty
  address no longer reaches the lookup as an address.
- **Publish and run the new migration.** `2026_12_11_000000_widen_socials_token_columns` makes
  `socials.token` and `socials.refresh_token` `text`, so an encrypted token longer than 4,000
  characters fits. Migrations are publish-only, so an existing application publishes them again;
  files it already has are left alone:

  ```bash
  php artisan vendor:publish --tag=laranail::authkit-social-login-migrations
  php artisan migrate
  ```

  On MySQL and MariaDB, changing `varchar` to `text` copies the `socials` table under a lock, so a
  large table wants a quiet window. PostgreSQL changes the type in place, and SQLite rebuilds the
  table. Rolling the migration back refuses while any stored token is longer than 4,000 characters.

## 0.2.1 to 0.3.0: provider sign-up follows the registration policy

Needs AuthKit 0.3 (`"laranail/authkit": "^0.3"`), the release that ships `RegistrationPolicyInterface`,
`AccountStatusInterface` and `ChosenPasswordsInterface`.

- **With `laranail.authkit.registration.enabled` false, a provider sign-in no longer creates
  accounts.** Set `laranail.authkit.registration.providers` to `true` to keep provider sign-up while
  the form stays closed.
- `ResolveSocialIdentity` takes `RegistrationPolicyInterface $registration` as its last constructor
  parameter. A subclass that overrides the constructor passes it on.
- A disabled account is refused at the end of every callback, by AuthKit. Nothing to change here.
- `SocialAccountService` takes `ChosenPasswordsInterface $chosenPasswords` as its last constructor
  parameter.
- `ResolveSocialIdentity` takes `ProvisionSocialUserInterface $provisioner` and the event
  `Dispatcher $events` after `RegistrationPolicyInterface $registration`, and no longer takes the
  `Hasher $hasher` second parameter, which provisioning made unused. A subclass that overrides the
  constructor drops it and passes the rest on; the container needs nothing.
- **A provider sign-up now dispatches `Registered` and `UserRegistered`.** A listener that sends a
  welcome email on `Registered` now sends it for provider sign-ups too. One that assumed a password
  was chosen should check `ChosenPasswordsInterface::chosen()`.
- **`unlink.trust_password_column` is deprecated.** Publish AuthKit's password-change migrations
  instead; once `password_set_at` exists the switch is ignored and each account answers for itself.

## 0.2.0 to 0.2.1: unverified accounts are claimed, and notices are sent

Needs AuthKit 0.2.2 or later (`"laranail/authkit": "^0.2.2"`), which ships `ClaimAccountInterface`,
`AccountClaimed` and `StartTwoFactorChallenge`.

- **A provider sign-in matched by address to an unverified account now claims it.** If the user
  model implements `MustVerifyEmail` and the account's address is unverified, its password,
  passkeys, second factor, sessions, tokens and other linked providers are removed before the new
  link is made, and the address is marked verified. A verified account, and a model without the
  contract, behave as before.
- **A claim from anywhere removes the account's linked providers**: AuthKit's password reset and
  emailed sign-in code included. `IdentityUnlinked` is not dispatched for them.
- **The deprecated implicit link refuses an unverified signed-in account.**
- **Linking and unlinking send AuthKit's security notice.** An application that sent its own turns
  them off with AuthKit's `laranail.authkit.security_notices.enabled` setting, which also
  turns off AuthKit's others.
- **A provider sign-in stops at the second factor.** An account with one enrolled is no longer
  signed in, or issued a token, on the provider alone; see *An account with a second factor* in
  [social login](social-login.md). The browser flow needs authkit-preset's challenge page.
- **`AbstractSocialCallbackController::__invoke()` gains a `TwoFactorAuthenticationInterface`**
  parameter. A subclass that overrides `__invoke()` must add it; one that overrides only
  `handlePassed()`, `passed()` or `failed()` needs nothing.
- **A caller of `StatelessSocialCallbackInterface::execute()` catches `SecondFactorRequired`.** It
  is thrown, not returned, so a caller written before this fails rather than receiving a token.
- **Constructors:** `StatelessSocialCallback` gains `TwoFactorAuthenticationInterface` and AuthKit's
  `StartTwoFactorChallenge`, as its last parameters. `ResolveSocialIdentity` gains `ClaimAccountInterface` and
  `SecurityNoticesInterface`, and `ConnectSocialAccount` and `SocialAccountService` gain
  `SecurityNoticesInterface`, each as the last parameter. All are resolved from the container, so
  only an application that constructs one itself passes them.

## 0.1.x to 0.2.0: `StatelessSocialCallbackInterface::execute()` takes its input

**Breaking, for PHP code that calls, implements or extends the session-less callback action.** API
clients are unaffected: `POST /api/auth/social/{provider}/callback` takes the same `code`, `state`
and `binding` as before. Applications that use the shipped routes and controller need no change.

The method was:

```php
public function execute(SocialIdentityProviderInterface $provider, string $guard, ?string $tokenName = null): ?TokenResult;
```

It is now:

```php
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialCallbackInput;

public function execute(
    SocialIdentityProviderInterface $provider,
    string $guard,
    StatelessSocialCallbackInput $input,
    ?string $tokenName = null,
): ?TokenResult;
```

`StatelessSocialCallback` no longer takes `Illuminate\Http\Request` in its constructor and reads
nothing from the framework request.

### What to change

- **Calling `execute()`.** Pass the input. From a validated callback request, build it with
  `StatelessSocialCallbackInput::fromRequest($request)`; anywhere else, construct it:

  ```php
  $token = $callback->execute(
      provider: SocialProvider::GOOGLE,
      guard: 'web',
      input: new StatelessSocialCallbackInput(code: $code, state: $state, binding: $binding),
  );
  ```

  A token name passed positionally as the third argument is now the fourth; pass it as
  `tokenName:`. The input refuses a blank `code`, and an empty-string `state` or `binding`, with an
  `InvalidArgumentException`; pass `null` for an absent one.
- **Binding your own implementation of the interface.** Add the `$input` parameter and read the code,
  state and binding from it rather than from a request.
- **Extending `StatelessSocialCallback`.** A constructor override must stop passing the `Request`.
- **Overriding `AbstractApiSocialController::callback()`.** Pass
  `input: StatelessSocialCallbackInput::fromRequest($request)` to the action, after validating.
- **A Socialite driver with no `setRequest()`.** The action hands the driver a request carrying the
  input's code and state, so such a driver is now refused with a `LogicException` with the binding
  off as well as on. Every driver extending Socialite's `AbstractProvider` has the method.
- **Fields beside the code.** The driver still sees what else the client posts beside the code, such
  as Apple's `user` object, but now through the input's `providerFields` rather than the live
  request. `fromRequest()` fills it; when you construct the input yourself, pass them:
  `new StatelessSocialCallbackInput(code: $code, state: $state, binding: $binding, providerFields: ['user' => $user])`.
  It refuses a `code`, `state` or `binding` among them, so the binding cannot reach the driver.

### Why

The action read its three inputs from a request injected into its constructor. That made it
callable only from an HTTP request, kept a request-derived value in an object the container could be
told to share, and under Octane a shared instance would have answered one request with the previous
one's code. Its inputs are now its parameters, like the family's other actions. It also works on a
copy of the driver Socialite caches, as the redirect leg already did, so the request, session, PKCE
and `stateless()` it sets never land on the driver the rest of the process shares.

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
  `StatelessSocialCallback` that overrides the constructor must also pass `ApiSignInAttempts`, and no
  longer the `Request` (see the section above).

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
