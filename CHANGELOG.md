# Changelog

All notable changes to `laranail/authkit-social-login` are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Security

- Removing a provider asked for no password when nothing recorded whether the account had chosen
  one, which is every migrated user, so a session alone could unlink. It is now asked unless the
  account is recorded as never having chosen one. `unlink.confirm_unrecorded_password` set to
  `false` restores the old rule.

### Changed

- Requires `laranail/authkit` `^0.7.0-rc.3`.

### Added

- `social()` on AuthKit's fluent chain, to set providers, linking and paths from a service provider.
- `linking.by_verified_email`: set `false` to stop a provider sign-in attaching itself to an account
  by its address. On by default.

### Added

- A preset mount with its own `domain` serves its social routes on that host only. A provider returns
  to the one `redirect` in `config/services.php`, so give it as a path (`/auth/social/google/callback`)
  or register each host's callback with the provider.

### Fixed

- `firebase/php-jwt` below 7.0.5 is now refused. Older releases encode an RSA public key that
  OpenSSL 4 rejects, so every Sign in with Apple callback failed on such a system.

## [0.6.0] - 2027-01-05

**Breaking:** `laranail/authkit` `^0.7` is required; 0.6 is no longer supported.

### Security

- A wrong password given to start a provider link counts once toward account lockout. AuthKit 0.7
  counts it itself, and this package counted it a second time.
- A Socialite driver that had resolved somebody answered the next callback with that person, without
  checking `state`. In a long-running worker such as Octane, that signed the next caller into the
  previous account. A driver that resolved somebody, or holds the request just handled, is now
  dropped after each request.
- **Guard isolation.** A callback on one guard could return an account of another guard's model,
  which a session guard then loaded as its own account with the same key. A callback now refuses an
  account its guard does not load, and provisions none the guard could not load.
- A JSON browser callback returned the account's details when a second factor was still owed. It now
  answers 202 `mfa_required` without them.
- Google's `with.hd` restriction was only sent to Google, so any Google account could sign in. The
  `hd` claim is now checked on every sign-in and connect. **Breaking** for an application that relied
  on `hd` as a hint only.
- A provider's verified address is linked to an account only when the stored address is the same
  apart from letter case, not merely equal under the database's collation.
- Linked identities, and their provider tokens, are removed when AuthKit deletes the account.
- `Social::toArray()` and `toJson()` no longer include `token` and `refresh_token`. **Breaking** for
  code that read them from the serialised form.
- A first provider sign-in on a guard other than the primary one created an account there. It now
  does only when the guard is listed in `registration.guards`, or its authkit-preset mount has
  `registration => true`. **Breaking** for an application that relied on it.
- A verified address linked the provider even while the account owed a second factor, or could not
  sign in. No link is written then. **Breaking:** an account with a second factor is no longer linked
  by address; its holder connects the provider once signed in.
- A model without `MustVerifyEmail` was linked by address even when its `email_verified_at` showed
  the address was never proved. It is now refused, unless `linking.trust_unverified_accounts` is on.
  **Breaking** for an application that never fills that column.
- A JSON browser callback for a disabled account returned its details. It now answers 422.
- The browser sign-in redirect and callback are limited to 60 requests a minute per address
  (`web.throttle_per_minute`).
- Two unlinks at once could remove an account's last two providers. The check and the delete now run
  in one transaction behind a lock on the account.
- Removing a provider from an account with a chosen password asks for that password, unless the
  session confirmed it recently. **Breaking** for a published view or client that sends none.
- The browser sign-in and connect flows use PKCE (`web.pkce`: Google, GitHub and X).

## [0.5.0] - 2026-12-30

### Changed -- requires `laranail/authkit ^0.6`

- **Breaking:** `laranail/authkit` is required at `^0.6` (was `^0.3`), and the repositories block
  lists `laranail/otp`, which AuthKit requires.
- **Breaking:** whether an account chose its password comes from `laranail/password`, now suggested.
  The `password_set_at` column is no longer read. `ProvisionSocialUser` records a provider-created
  account's password as generated, and takes `ChosenPasswordsInterface` as a second constructor
  parameter. Without that record, `unlink.trust_password_column` would have let such an account
  remove its only way to sign in. See [Upgrading](docs/upgrading.md).

### Security -- social connect start is POST-only, throttled and lockout-aware

- `POST /{prefix}/social/{provider}/connect` replaces the GET start route. It is CSRF-protected and
  throttled per account through the named `laranail-social-connect` limiter. The Social Accounts
  page's **Connect** control now submits a CSRF-protected POST form.
- The reauthentication password is accepted only from the POST body (or a fresh session
  confirmation); a `password` query parameter is ignored, keeping credentials out of URLs, logs and
  browser history.
- Failed reauthentication passwords on connect start are recorded through AuthKit's
  `AccountLockoutInterface`, a start that proved the password clears them, and a locked account is
  refused even with a confirmed session. A start that rode on an earlier confirmation clears
  nothing. An unverified-address refusal is not counted as a password failure.
- A `password` that is not a string (a JSON number, boolean or list) is ignored rather than cast and
  checked, which would have escaped the lockout count.
- CSRF is checked on the start route when the request has a session, so a token client on a
  sessionless mount is not answered with a 500.
- **Breaking:** a `GET` to the start route now answers 405. A published or hand-written Connect link
  must become a `POST` form with `@csrf`. `ConnectSocialAccount` takes `AccountLockoutInterface` and
  the config `Repository` as two new constructor parameters. See
  [Upgrading](docs/upgrading.md).

### Fixed -- API social sign-in honours configured provider scopes and parameters

- The API redirect and callback now apply each provider's configured `scopes` and `with`
  parameters through the same helper as the browser flow, so Google's `hd` Workspace restriction,
  custom scopes and similar parameters reach API sign-ins too. Driver options are resolved by the
  provider slug, so LinkedIn and Slack use their own config blocks, and are applied after any
  `stateless()` replacement driver.

## [0.4.1] - 2026-12-15

### Changed -- `laravel/framework` floor raised to 13.46

- `laravel/framework` now requires `^13.46`. Releases from 13.0.0 to 13.45.x are named by security
  advisories published on 2026-11-17, 2026-11-24, 2026-12-02 and 2026-12-09, and Composer's security
  blocking refuses them, so no installation could resolve to them anyway; the constraint now says so.

## [0.4.0] - 2026-12-11

### Added -- an identity that does not depend on Socialite

- `ExternalIdentity`: the person a provider says signed in, with the provider's identifier (never
  blank), the address, name, nickname, avatar, the OAuth tokens where the protocol has them, and the
  provider's claims. `ExternalIdentity::fromSocialite()` builds one from a Socialite user. An OIDC
  claim set or a SAML assertion can now go through the same lookup, link and sign-up rules. See
  [identities from other protocols](docs/social-login.md#identities-from-other-protocols).

### Changed -- the sign-in seams take an ExternalIdentity (breaking for implementers)

- `ResolveSocialIdentityInterface::execute()`, `CreateSocialAccountActionInterface::execute()` and
  `ProvisionSocialUserInterface::create()` take an `ExternalIdentity` instead of a Socialite user. A
  class implementing one must change its signature; see [upgrading](docs/upgrading.md).
- The provider's `hasVerifiedEmail()` reads the identity's `claims`, which hold what the Socialite
  user's `getRaw()` returned, so the trust decision is unchanged.
- The browser callback, the API callback and the connect flow refuse a provider answer with no
  identifier through `ExternalIdentity`, with the same responses as before. A blank address, name,
  nickname or avatar now reads as missing.

### Deprecated

- Passing a Socialite user to `ResolveSocialIdentity::execute()`, `CreateSocialAccountAction::execute()`
  or `ProvisionSocialUser::create()`. It is converted and still works, with an `E_USER_DEPRECATED`
  notice naming the method; it stops being accepted in 0.5.

### Fixed -- Apple sign-in on the lowest allowed dependencies

- `lcobucci/clock` below 3.0 is now refused. `socialiteproviders/apple` permits `lcobucci/clock ^2.0`
  beside `lcobucci/jwt ^5.0`, but jwt 5's `LooseValidAt` takes a `Psr\Clock\ClockInterface`, which
  clock 2's `SystemClock` does not implement: every Apple identity-token check failed with a
  `TypeError`. clock 3's `Lcobucci\Clock\Clock` extends the PSR interface, so it satisfies both jwt
  majors. An install that resolves the newest versions was never affected.

### Fixed -- a long provider token no longer fails the sign-in

- `socials.token` and `socials.refresh_token` were `string(4000)`, but they hold the `encrypted`
  cast's payload, about 1.8 times the token plus 175 characters. A token over 2,143 characters, such
  as a Microsoft Entra access token carrying group claims, was refused by MySQL in strict mode and by
  PostgreSQL, failing the sign-in; SQLite stored it. A new migration,
  `2026_12_11_000000_widen_socials_token_columns`, makes both columns `text`. Its rollback refuses
  while a stored value is longer than 4,000 characters. See [upgrading](docs/upgrading.md).

## [0.3.0] - 2026-12-10

### Added -- GitLab, Bitbucket, Slack and Microsoft

- Four providers, each a `SocialProvider` case with its own verification answer. GitLab is read from
  REST API v4 (Socialite's driver still asks for v3) and trusts an address whose `confirmed_at` is
  set; `AUTHKIT_GITLAB_HOST` reaches a self-managed instance. Bitbucket trusts the address
  `/user/emails` marks primary and confirmed. Slack signs in through `slack-openid` on its
  `email_verified` claim. Microsoft links explicitly only, like Facebook, because Microsoft documents
  its `email` claim as mutable and not for authorization; `AUTHKIT_MICROSOFT_TENANT` narrows the
  directory. Fourteen `AUTHKIT_*` names.

### Changed -- a provider sign-up asks AuthKit's registration policy

- Requires `laranail/authkit` `^0.3`, the release that ships `RegistrationPolicyInterface`,
  `AccountStatusInterface` and `ChosenPasswordsInterface`. See [upgrading](docs/upgrading.md).
- A first sign-in that would create an account now asks AuthKit's `RegistrationPolicyInterface`
  for `RegistrationPath::Provider`. Switching registration off (`laranail.authkit.registration.enabled`)
  used to leave this way in open; it now closes it too, unless `registration.providers` is set to
  `true`. A refused sign-up writes nothing and fails like any other callback. Existing accounts
  still sign in.
- `ResolveSocialIdentity` takes `RegistrationPolicyInterface`, `ProvisionSocialUserInterface` and
  the event `Dispatcher`, appended to its constructor.
- A disabled account (AuthKit's `AccountStatusInterface`) is refused here too, by AuthKit's
  `LoginUserInterface` and `IssueTokenForUserInterface`, which every callback ends at.
- The last provider can be unlinked exactly when the account's holder chose a password, read from
  AuthKit's per-account `password_set_at` once its password-change migrations are published.
  `SocialAccountService` takes `ChosenPasswordsInterface` as its last constructor parameter.

### Added

- `ProvisionSocialUserInterface` creates the account a first provider sign-in registers. The
  default, `ProvisionSocialUser`, does what the resolver did before; an application binds its own
  to fill more columns.
- A provider sign-up that creates an account dispatches Laravel's `Registered` and AuthKit's
  `UserRegistered`, as the password form does, so welcome and onboarding listeners no longer skip
  it. Signing in with an existing account dispatches neither.

### Removed

- The `Hasher $hasher` parameter of `ResolveSocialIdentity`, unused since provisioning moved to
  `ProvisionSocialUser`, which hashes the random password itself. It was briefly kept and deprecated
  on this branch, but this release changes the constructor anyway, and nothing constructs the class
  by hand: measured 2026-12-10 across 197,894 PHP files in the org trees and client work, vendor
  excluded, no `new ResolveSocialIdentity(`, no subclass and no `makeWith` (positive controls: 3
  and 3,025). The container builds it, so nothing changes for an application.

### Deprecated

- `unlink.trust_password_column` (`AUTHKIT_SOCIAL_UNLINK_TRUSTS_PASSWORD`): read only while
  `password_set_at` is absent, and removed in 1.0. It trusted any non-empty password, including the
  random one provisioning wrote.

## [0.2.1] - 2026-12-10

### Security -- a provider sign-in claims an unverified account

- Someone could register in another person's address, never verify it, link their own GitHub
  account, and keep it: when the address's owner later signed in with Google, the provider was
  linked to that account and the registrant's password and links survived. A sign-in matched by a
  provider-verified address to an unverified account now claims it through AuthKit's
  `ClaimAccountInterface`, which removes everything the registrant could have added, before the new
  link is made. Applies when the user model implements `MustVerifyEmail`.
- New listener `Listeners\RemoveLinkedIdentities` removes every linked provider when AuthKit
  dispatches `AccountClaimed`, so a password reset or an emailed sign-in code that claims an account
  removes them too.
- The deprecated `linking.implicit_on_callback` refuses to link to a signed-in account whose
  address is unverified.

### Security -- a provider sign-in stops at the second factor

- A provider sign-in signed an account with a second factor enrolled straight in, in the browser,
  and issued it a token over the API, so the factor protected only the password. It now stops at the
  challenge, as a password sign-in does: the browser is handed to authkit-preset's challenge page
  under `AuthKit::TWO_FACTOR_PENDING` (or refused when there is none), and the API answers `202
  mfa_required` with the same body as AuthKit's password sign-in, through the new
  `Exceptions\SecondFactorRequired`.

### Added -- link and unlink notices

- Linking a provider to an existing account, and unlinking one, sends AuthKit's
  `AccountSecurityChanged` notice (`IDENTITY_LINKED`, `IDENTITY_UNLINKED`). A provider that creates
  the account sends nothing.

### Changed

- Requires `laranail/authkit` `^0.2.2`, the release that ships the claim, its event and
  `StartTwoFactorChallenge`. See [upgrading](docs/upgrading.md).

### Fixed -- an API sign-in leaves nothing of the attempt on the driver

- Both API legs now end with `ApiSignInAttempts::detach()`, in a `finally`, which points the driver
  copy they worked on at a blank request. Since 0.2.0 each leg clones the driver Socialite caches, so
  `detach()` had no caller; but a clone is shallow, and a driver that keeps its request in an object
  the copies share -- a decorator around another provider bound with `Socialite::extend()` -- still
  carried the last attempt's session (`state`, PKCE verifier, Apple's nonce) and `code` into the next
  request in the same worker. A test with such a decorator fails without either call.
- `ApiSignInAttempts::detach()`'s `$request` is optional: left out, the driver gets a blank request.
  Passing one works as before.

## [0.2.0] - 2026-12-10

### Changed -- BREAKING: requires AuthKit 0.2

- `laranail/authkit` is required at `^0.2`, the first release with `AbstractAuthController::presentUser()`,
  which the callback's JSON branch now sends the user through. Against AuthKit 0.1.x that branch would
  call a method that does not exist, so the constraint is what keeps the two from being installed together.

### Security -- the JSON callback no longer sends the encrypted two-factor secret

- A web callback answered as JSON put the signed-in model straight into `data.user`, so any
  attribute its `$hidden` did not list went to the client -- Fortify's two-factor secret and
  recovery codes among them, as ciphertext. It now goes through AuthKit's user presenter, which
  removes the stored credentials whatever the model says. `tests/Architecture/UserPresentationTest.php`
  fails on a response that bypasses it. This needs the AuthKit release that adds the presenter, which
  is why `laranail/authkit` is required at `^0.2` (above).

### Security

- **`socialiteproviders/apple` is required at `^6.1`** (was `^5.10 || ^6.0`). 5.x never checked an
  identity token's audience, so a token Apple issued to another application was accepted; it read
  the nonce only to copy a matching state into the session, so a token minted for another sign-in
  was accepted too; and it exchanged the code before checking the state. All three were confirmed
  against 5.10.0 with the end-to-end Apple test. v0.1.1 allows 5.10, and a `--prefer-lowest`
  install of it resolves there; 0.2.0 refuses it. Run `composer update socialiteproviders/apple`
  if your lock holds a 5.x.
- **`lcobucci/jwt` older than 4.2 is refused** (a `conflict` entry). apple 6.1.0 uses
  `HasClaimWithValue`, which first ships in lcobucci/jwt 4.2.0, yet declares `^4.1.5 || ^5.0`; with
  4.1.x installed every Apple callback failed with a 500 (it failed closed: no one was signed in). The
  `^5.10 || ^6.0` that 0.1.1 allows can reach that pairing too.
- **Breaking for API clients:** session-less social sign-in is bound to the client that started it.
  The API called Socialite's `stateless()` and put nothing in place of the `state` check it drops,
  so the callback exchanged any code it was handed: login CSRF and the replay of a leaked code were
  both open (RFC 9700, sections 2.1 and 4.7). The redirect now returns `state` and a secret `binding`
  with the URL, and the callback requires both back, for the same provider and guard, within ten
  minutes, once, compared in constant time and spent before the exchange. The attempt lives in the
  cache (`api.binding.store`), so Socialite's own state check runs again. Google, GitHub and X are
  also asked for PKCE (S256), configurable in `api.pkce`. `AUTHKIT_SOCIAL_API_REQUIRE_BINDING=false`
  restores the old exchange and removes this protection. Both API responses now carry
  `Cache-Control: no-store`. See `docs/upgrading.md` for the client changes.

### Changed

- **Breaking:** `StatelessSocialCallbackInterface::execute()` takes its input as a parameter:
  `execute($provider, $guard, StatelessSocialCallbackInput $input, ?string $tokenName = null)`. The new
  `final readonly` `StatelessSocialCallbackInput` carries the `code`, `state` and `binding`, and the
  provider's other fields (`providerFields`, such as Apple's first-sign-in `user` name); it refuses a
  blank code or a provider field named `code`, `state` or `binding`, keeps all but the state out of
  stack traces, and has `fromRequest()` for a validated callback request. `StatelessSocialCallback` no longer takes the framework `Request` in its
  constructor and reads nothing from it: an action holding a request was callable from HTTP only, and
  a shared instance under Octane would have read a previous request's code. The driver gets a request
  of its own carrying the code, state and provider fields, on a copy of the driver Socialite caches,
  so the binding never reaches it and nothing the attempt sets outlives it. A driver with no
  `setRequest()` is now refused with the binding off too. The HTTP API is unchanged. See
  `docs/upgrading.md`.
- A provider that cannot be reached, or that answers the code exchange with a 5xx, now reads as
  unavailable instead of a server error: the API and JSON callbacks answer **503** with
  `status: unavailable`, the browser callbacks send the user back with a retry message, and a
  `SocialProviderUnavailableException` naming the provider is reported. It was a 500 on all three
  callbacks. A provider's 4xx is still a failed sign-in (422).
- The API redirect leg works on a copy of the driver Socialite caches, with a blank request, so the
  scopes, PKCE and session it sets no longer land on the driver the rest of the process shares.
  `StatelessSocialRedirect` no longer takes the framework `Request`.
- **Breaking for PHP 8.4 consumers:** the PHP floor is now `^8.5` (was `^8.4.1 || ^8.5`). An
  application on PHP 8.4 stays on the previous release. CI requires PHP 8.5 and runs PHP 8.6 as an
  informational job that cannot block a merge, since Laravel 13 supports PHP 8.3 to 8.5 only.
- Run shared facade/config-key guards and two-request state isolation checks alongside real driver-contract and published-config tests.
- Inject authentication service dependencies; retain documented line-level exceptions for public static compatibility APIs and framework-owned construction.

- Standardized the README, documentation navigation, installation and feature-scope guidance;
  added localization and troubleshooting references and corrected stale setup instructions.
- Aligned contribution guidance and GitHub issue/PR templates with the shared repository conventions.
- The connect and linked-accounts controllers refuse a request with no authenticated user with a
  `LogicException` naming the route, and a passed social result with no user is refused before
  sign-in. Both were a `TypeError` further in; each arises only from a misregistered route.

### Added

- Provider authentication success/failure and identity link/unlink events, with metadata-only payloads and idempotent mutation dispatch.
- Larastan at level 8 over `src/` and `database/` (`composer analyse`), run in CI with a baseline that
  may shrink but never grow, and a guard refusing any baseline entry that means the code cannot work.
- A documentation guard: exact page count, index footers, README links, one H1 per page, and a
  two-way check between the environment names the config reads and the ones the docs name.
- An end-to-end Sign in with Apple test: the redirect, then the `form_post` callback carrying an RS256
  identity token signed by a key pair made at run time and published as a JWK. It signs a new person
  in, links an existing account by verified address, and refuses a token signed by another key or an
  unpublished one, an expired one, one from another issuer, one for another client, one carrying
  another sign-in's nonce, and a callback with the wrong state before the code is exchanged.

- Collect architecture tests in the default PHPUnit suite and require package-tools `^0.1.13` for shared guards.

- GitHub and Facebook providers, installer credential setup, and Blade icons. GitHub uses verified
  primary email addresses; Facebook supports explicit linking and subsequent provider-ID login.
- Invalid state, rejected provider exchanges, and missing provider IDs are rejected without
  authenticating or creating a social identity.

- Installer `--dry-run` previews selected actions without file changes, and repeatable `--skip`
  leaves selected steps untouched. Unknown step names fail before any writes; `--force` remains supported.

- Publishable English translations for package-owned messages and application language overrides.
- Release workflow: a `workflow_dispatch` that re-runs a release against a tag that already exists. A release tag can never be moved or reused, so a run that died at `composer install` or in the SBOM step was previously unrecoverable.

### Changed

- A tag-driven release workflow: it builds the GitHub release body from this file's matching
  section, marks any `-` suffix as a pre-release, and attaches a CycloneDX SBOM. The package had
  none, which is why it has tags and no GitHub releases.
- CI gained a weekly scheduled run on the default branch. Nothing ran on a merge, so drift on
  `main` was invisible until an unrelated pull request went red.

- CI runs sequential tests on PHP 8.5 against MySQL, MariaDB, and PostgreSQL alongside SQLite.
  Database jobs disable coverage, and the test harness registers migrations consistently across drivers.
- Release workflow: `Latest` is no longer asserted for every final tag. A `latest` dispatch input set to `false` lets a patch to an older line publish without demoting a newer one, and the tag shape is validated against the release conventions before anything is published.
- The credential-literal guard's `minFiles` floor now equals the number of files it actually inspects, so a glob that stops matching fails instead of reporting a clean tree.
- Release workflow: `permissions` is read-only at the top level and widened to `contents: write` on the release job only, so a job added later starts with no write access. The tag trigger is one pattern rather than two -- GitHub's `*` matches `.` and `-`, so `v*.*.*` already starts on `v0.1.0-rc.1`.

### Removed

- **BREAKING: `web.enabled` and `AUTHKIT_SOCIAL_WEB_ENABLED` are gone.** The browser surface is now
  gated by declaring `Simtabi\Laranail\AuthKit\Support\AuthKit::SOCIAL_LOGIN` in
  `laranail.authkit.fortify.features`. It was a second switch that could disagree with the first,
  and it failed silently: the buttons component renders an empty provider list as no markup, so an
  application with everything else configured saw nothing and had no error to follow. See
  [the upgrade guide](docs/upgrading.md). **A deployment that does not declare the feature loses its social
  buttons and browser routes after this change.** `enabled` and `api.enabled` are unaffected.

### Fixed

- **The API sign-in redirect asks for the configured `scopes` and `with` parameters**, as the browser
  redirect already did. It sent the driver's defaults only, so Google's `hd` domain hint and
  `prompt=select_account` never reached the provider on the API. Both legs now read them through
  `Support\ProviderOptions`.

- API sign-in with X failed before returning a URL ("Session store not set on request"), because
  X's driver keeps its PKCE verifier in a session; the attempt now has one. Apple's API redirect now
  keeps the nonce its callback checks, which the stateless exchange had nowhere to keep.

- The installer's provider prompt crashed before it appeared. Run without `--social` in an
  interactive terminal -- the path `docs/getting-started.md` documents -- it passed Symfony's
  `ChoiceQuestion` an array default, a `TypeError`. A label default is no better: the multiple-choice
  prompt looks defaults up by key, warns, and retries without limit. The default is now Google's key.
  Every installer test passed `--social`, so none reached the prompt; two now answer it through the
  real question helper. Larastan had reported the bug, and the baseline held it.
- `SocialProvider::hasVerifiedEmail()` short-circuits on `assertsEmailVerified()`. The documented
  takeover guard is both halves; only one was consulted, so the two exhaustive matches were
  expected to agree rather than made to. Nothing was exploitable — the one provider asserting
  nothing already returned false — but a later case reading a claim while asserting nothing would
  have linked on an unverified address.
- `laranail/authkit` is required at `^0.1.2`, the version that first ships `AuthKit::socialLoginEnabled()`. At `^0.1.1` a stable install resolved authkit v0.1.1, which does not define that method, and the service provider calls it while booting -- so the package fataled on boot rather than failing to resolve.
- Release workflow: the CHANGELOG extractor stopped at the next version heading only, so the **last** section in the file ran to EOF and the release body ended in `[0.1.0]: https://...` link-reference lines. It now also stops at the link block.
- The installer warns when it finishes if AuthKit's `social-login` feature is still undeclared. The feature lives in the core's config, so the installer cannot set it, and without it a complete install renders no provider buttons and mounts no browser routes -- silently.
- `docs/getting-started.md` still said the package registers its web routes and button component as soon as it is installed, and the README implied the installer switches everything on. Both now state the two switches and that they are different scopes. `docs/upgrading.md` was missing from the README's documentation index, so the one page an upgrading operator needs was unreachable from it.
- `SocialProvider`'s docblock and `docs/social-login.md` still promised that both verification matches are exhaustive. Since `hasVerifiedEmail()` short-circuits on `assertsEmailVerified()`, a provider that asserts nothing never reaches the claim match, so only a provider claiming to verify must declare a claim shape -- and `self::FACEBOOK => false` in the second match is no longer reachable. The docs say this, and the contributor instruction no longer asks for an arm that would never run.
- The feature-gate test asserting that no provider buttons render set no client id, and `SocialProviders::buttons()` skips a provider without one -- so it passed whatever the gate answered. Proved by hard-wiring the gate to true, which left that test green while the two either side of it failed. It now configures credentials, so the feature is the only thing missing.

## [0.1.1] - 2026-11-13

### Added

- **An explicit connect flow for enabled providers.** `…social.connect` and
  `…social.connect.callback` sit behind `auth`, so connecting is declared by the endpoint reached
  rather than inferred from being signed in on the guest sign-in pair. Starting an attempt requires
  a recently confirmed credential; the attempt is single-use and bound to the initiating user,
  guard, provider and authentication context; an identity owned by another account is refused and
  never transferred; an identity this user already owns returns unchanged. Nothing in the flow
  signs anyone in or reads an email address — those rules are AuthKit's `IdentityLinkingInterface`,
  which has nowhere to put an address. A **Connect** action now appears on the Social Accounts page
  for every configured provider that is not yet linked, and a token-authenticated client carries
  the attempt back as `link_token`. See `docs/social-login.md`. Closes
  [#12](https://github.com/laranail/authkit-social-login/issues/12).

### Changed

- Requires `laranail/authkit ^0.1.1`, the first release carrying `IdentityLinkingInterface`.

### Security

- **A provider callback no longer switches the signed-in account.** When an identity already
  belonged to another user, `ResolveSocialIdentity` matched it first and returned that owner, and
  the callback controller then signed them in — so completing a provider flow while authenticated
  as one account could replace the session with another. The callback is now refused in that case:
  the session is not switched and the identity is not transferred. The signed-in user is also read
  through the guard the callback is for rather than the default guard, which answered null — and so
  looked like "nobody is signed in" — on any application not using the default.
- **An unlinked identity is no longer attached to whoever happens to be signed in.** The callback
  linked on `auth()->check()` alone, with no connect intent, no recent reauthentication and nothing
  binding the callback to the request that began it, so an unattended session was enough to add a
  permanent new way into an account. Connecting a provider deliberately goes through AuthKit's
  `IdentityLinkingInterface` ([authkit#64](https://github.com/laranail/authkit/pull/77)).

### Changed

- **`linking.implicit_on_callback`, off by default.** The previous implicit-linking behaviour is
  preserved behind this flag so an application depending on it keeps working while it migrates, and
  is deprecated. See `docs/social-login.md`.

### Added

- **Social Accounts management page** listing supported providers and showing which accounts are linked. It uses the authkit-preset dashboard when that package is installed and remains usable without preset components otherwise.
- **Automatic migration publishing during installation**, including when no provider is selected, so the `socials` table is available when the account page is used.

- **Web routes.** `social.redirect`, `social.callback` and the authenticated connected-account
  endpoints, configured under `web.*` (enabled, guard, prefix, route-name prefix, middleware,
  after_login, failed_redirect, routes_mode). Each defaults to the preset's value, so an installed
  `laranail/authkit-preset` keeps owning the shape and this package inherits it.
- **A reusable buttons component**, `<x-laranail-authkit-social-login::social-buttons />`, plus the
  five provider icons and a `ui` block for label, icon, class and order. A provider renders only
  when it is both listed in `providers` and has a client ID.
- **An installer**, `php artisan laranail::authkit-social-login.install`, which publishes the config
  and migration, records providers, and writes the OAuth credential and callback variables.

  The callback accepts GET and POST and drops the CSRF middleware, because Apple forces
  `response_mode=form_post` and POSTs from its own servers with no session or token.

- **Unlinking a social account** (`UnlinkSocialAccountInterface`, `SocialAccountService`), with the
  rule that matters: the **last remaining link cannot be removed**.

  The obvious rule — allow it when the user has a password — fails in the dangerous direction.
  `ResolveSocialIdentity` provisions a social account with `Hash::make(Str::random(32))`, a password
  the user has never seen, and Laravel's schema makes the column NOT NULL, so it is populated for
  exactly the accounts most at risk. Nothing in a hash distinguishes a chosen password from a
  generated one, so this package does not guess. An application that records whether a password was
  actually chosen can lift the restriction with
  `laranail.authkit-social.unlink.trust_password_column`.

  `canUnlink()` is exposed separately so a UI can disable the control and explain, rather than
  offering an action that then refuses.

- **Social sign-in for clients with no session** (`AUTHKIT_SOCIAL_API_ENABLED`, off by default).
  `GET /api/auth/social/{provider}/redirect` hands the client a URL to open;
  `POST /api/auth/social/{provider}/callback` takes the returned `code` and issues an API token.

  It takes an authorization **code**, not an access token, and that is the whole design. Socialite's
  `userFromToken()` calls the provider's userinfo endpoint, whose response carries no audience claim
  — so a token minted for a *different* application by the same provider cannot be told apart from
  one minted for this one, and anyone able to obtain one for their own app could present it and be
  signed in as that provider's user. Apple's identity token is no better: the community provider
  constrains issuer, signature and expiry and never adds `PermittedFor`. With the code flow this
  package performs the exchange using its own client secret, and a code issued to another
  application simply fails it.

  Both endpoints run the same `ResolveSocialIdentity` as the browser flow, so the API cannot grant
  what a browser could not, and a failure returns 422 with a deliberately unspecific message.

- **A registered provider can carry its Socialite driver class.** Registering with the registry and
  binding the Socialite driver were separate steps, and nothing warned when the second was forgotten
  — the slug resolved and then Socialite threw at the callback. `IdentityProvider` now takes an
  optional `driverClass` and this package binds it.

  Note the timing: SocialiteProviders dispatches `SocialiteWasCalled` exactly once, from its own
  `app->booted()` callback, so a provider must be registered during some package's `boot()`. That is
  the constraint every SocialiteProviders package works under.

- **Apple as a provider** (`SocialProvider::APPLE`), through `socialiteproviders/apple`. It asserts
  `email_verified` like the other OpenID-style providers, so it can auto-link, and it routinely sends
  that claim as the string `"true"` rather than a boolean — covered by a test, because a stricter
  reader would silently reject every Apple sign-in.

  Apple needs three things the others do not, all documented in `docs/social-login.md`: the
  `client_id` is the Services ID rather than the App ID; the `client_secret` is a short-lived ES256
  JWT that Apple caps at six months and that must be rotated out of band; and because it requests the
  `name` and `email` scopes it replies with `response_mode=form_post`, so it **POSTs** the callback.
  A GET-only or CSRF-protected callback route answers Apple with a 405 or a 419 and the sign-in dies
  silently. `laranail/authkit-preset` registers the route accordingly.

- **Social login, extracted from `laranail/authkit`.** Fifteen classes, the `socials` migration and
  its factory, plus the provider credential block that was `laranail.authkit.social` and is now
  `laranail.authkit-social`. Provider env variable names are unchanged.

  The two abstract controllers gained an explicit
  `use Simtabi\Laranail\AuthKit\Http\Controllers\AbstractAuthController;`. They previously resolved
  it by same-namespace lookup, which the move breaks — silently, because the file still parses.

- Package skeleton: service provider, vendor-scoped config key and publish tag, CI, and the
  naming-convention guard every laranail package carries.

  Unlike its sibling packages, this one is **on by default**
  (`AUTHKIT_SOCIAL_ENABLED`, default `true`). The others are inert placeholders whose installation
  must not change behaviour; this package takes over social login that `laranail/authkit` used to
  provide, so an application upgrading across the extraction already has it configured. Defaulting
  off would disable social login during a routine `composer update`, with nothing reported.

- CI actions pinned to commit SHAs, per the org standard. The four existing authkit siblings still
  float on `@v5` — a separate cleanup.

### Changed

- **Test credentials are generated at run time.** Passwords, secrets and tokens in the tests and the
  workbench factory come from package-tools' `TestCredentials`, so no literal reaches the repository
  for a secret scanner to report. `tests/Architecture/NoLiteralCredentialsTest.php` fails the suite
  on any literal left behind. The `laranail/package-tools` floor is now `^0.1.10`, the first release
  that also ships `assertCredentialPurposesAreWordsIn()`: a second test keeps every
  `TestCredentials` purpose a single plain lowercase word, since a secret scanner reads a compound
  purpose as the password.

- Pull requests run `composer pint` (Pint with the shared laranail config, check-only) in a new
  *Code style* workflow. `SocialAccountsController` was the one file not already formatted to it.

- The `vcs` repository entries for `laranail/captcha` and `db-tools` are gone. Nothing in this package's
  `require` or `require-dev` closure pulls them in (`composer why` finds none of them installed),
  so they only told Composer to clone repositories it never used. The Packagist exclusion for
  `laranail/*` stays.

- **The config is read at `laranail.authkit-social-login` again, and published to
  `config/laranail/authkit-social-login.php`.** An interim change on `main` (never tagged) had moved
  it to the bare `authkit-social-login` key and `config/authkit-social-login.php`, which sits in
  Laravel's flat config map beside every other package's. The registration now goes through
  package-tools' `hasConfigFile()`, every read goes through `Support\SocialConfig`, and
  `ConfigKeyTest` scans `src/` and `routes/` for a bare read in both the `config('…')` and
  `config(key: '…')` forms. A config published at the bare path is still honoured (see
  *Deprecated*). Provider environment variable names are unchanged.
- **`composer.json` `authors` email is `opensource@simtabi.com`**, the community metadata address,
  replacing `hello@simtabi.com`.

- **Breaking. The package is now `laranail/authkit-social-login`**, matching the repository, which
  was renamed to `laranail/authkit-social-login` while this manifest went on declaring
  `laranail/authkit-social`. Composer resolved it the whole time through GitHub's rename redirect,
  so nothing failed and nothing flagged it — until the redirect is the only thing holding the
  dependency graph together and a new repository under the freed name would silently take its place.

  Every public name derives from the package slug, so all of them move with it:

  | Surface | Before | After |
  |---|---|---|
  | Config key | `laranail.authkit-social` | `laranail.authkit-social-login` |
  | Config file | `config/laranail/authkit-social.php` | `config/laranail/authkit-social-login.php` |
  | Publish tag | `laranail::authkit-social-<suffix>` | `laranail::authkit-social-login-<suffix>` |
  | View namespace | `laranail/authkit-social::` | `laranail/authkit-social-login::` |
  | Translation namespace | `laranail/authkit-social::` | `laranail/authkit-social-login::` |
  | Blade component prefix | `laranail-authkit-social::` | `laranail-authkit-social-login::` |
  | Artisan command | `laranail::authkit-social.<command>` | `laranail::authkit-social-login.<command>` |
  | Middleware alias | `laranail-authkit-social` | `laranail-authkit-social-login` |

  **A published config file does not migrate itself, and it fails silently.** An application that
  ran `vendor:publish` holds `config/laranail/authkit-social.php`; this release reads
  `laranail.authkit-social-login`, so that file stops being consulted and every value in it reverts
  to the packaged default with no error. Re-publish, or rename the file and its key. Provider env
  variable names are unchanged.

  Entries below this one name the old keys because that is what shipped under them; they are left
  as written rather than rewritten into a history that did not happen.

- **`socials.avatar_path` is now `socials.avatar_url`.** It never held a path. The column is written
  from `$socialUser->getAvatar()`, which every provider returns as a remote URL, and nothing ever
  downloaded a file — so the name described an intention that was not implemented, and a reader
  taking it at face value would render it as a local asset. A rename migration ships with it; the
  value is unchanged.

- **`SocialProvider::TWITTER` is now `SocialProvider::X`, value `twitter` → `x`.** Breaking for
  anyone referencing the case, the route value, or the stored `socials.provider` value; the env
  prefix moves from `AUTHKIT_TWITTER_` to `AUTHKIT_X_`. Applications with existing X links need
  `UPDATE socials SET provider = 'x' WHERE provider = 'twitter'`.

  The legacy `twitter` driver key is deliberately not used: it is the OAuth 1.0a fallback described
  above. `x` resolves straight to Socialite's `XProvider`.

- **A provider's Socialite driver key is now separate from its slug.** The slug is stored data — the
  route value and what is written to `socials.provider` — while the driver key belongs to Socialite
  and does change. `SocialProvider::LINKEDIN` keeps the slug `linkedin` and drives
  `linkedin-openid`, and credentials publish under the driver key so the driver actually in use is
  the one that receives them.

- **The email-trust policy moved onto `SocialProvider`.** What was a hardcoded allow-list inside a
  private method is now `assertsEmailVerified()` (does this provider assert verification at all) and
  `hasVerifiedEmail()` (does this payload satisfy that provider's own claim). Both matches are
  exhaustive, so adding a case forces an explicit decision instead of silently inheriting one, and
  adding a provider is a single arm rather than an edit to the resolver.

  Behaviour for Google, LinkedIn, and PayPal is unchanged. A test now pins that a claim carrying the
  wrong key for a provider does not count as verification.

### Deprecated

- **The bare `authkit-social-login` config key**, and the `config/authkit-social-login.php` file it
  loads from. When an application still has it, each key it sets wins over the scoped default (a
  whole-block read shallow-merges it over the scoped block, as `mergeConfigFrom()` did), and the
  provider emits one `E_USER_DEPRECATED` at boot naming the replacement. Republish with
  `php artisan vendor:publish --tag=laranail::authkit-social-login-config`. The earliest release that
  could stop reading it is the next minor after 0.1.

### Removed

- **`SocialProvider::FACEBOOK`, and its config block.** Breaking for anyone referencing the case or
  setting `AUTHKIT_FACEBOOK_*`. Facebook returns no email-verification flag — only an inference from
  its documentation — and an address that cannot be shown to be verified must never auto-link, because
  anyone able to register an account carrying someone else's address would otherwise take over that
  account. It was previously listed as supported while being unable to authenticate at all.

### Fixed

- **The declared floor for `socialiteproviders/manager` did not work.** The manifest said `^4.4`;
  every driver throws `TypeError: array_keys(): Argument #1 must be of type array, string given`
  on anything below 4.10. In 4.9.0 the closure `SocialiteWasCalled::extendSocialite()` hands to
  `$socialite->extend()` calls `$this->buildProvider(...)`, and Laravel's `Manager::extend()`
  rebinds a custom-driver callback to the manager — so `$this` is the `SocialiteManager`, and its
  own two-argument `buildProvider($provider, $config)` receives the provider *name* where a config
  array belongs. 4.10.0 captures `$extendSocialiteBy = $this` first, which is immune to the
  rebinding. Floor raised to `^4.10`.

  Nothing in the suite could see this until `--prefer-lowest` landed: a normal install resolves the
  newest 4.x and passes.

- **A registry-contributed provider could not be signed in with.** `Social::$casts` cast `provider`
  straight to the `SocialProvider` enum, so storing or reading a slug with no enum case threw
  `ValueError: "okta" is not a valid backing value`. A sub-package could register a provider, render
  its button and bind its Socialite driver — and then the first person to actually use it made the
  row unreadable. The seam worked right up to the point of being used.

  `IdentityProviderCast` resolves through the enum first and the registry second, and returns an
  unresolvable slug as a plain string rather than throwing: a sub-package can be removed while its
  rows remain, and such a link should still be listable and unlinkable rather than poisoning the
  whole account.

- **X and LinkedIn could not authenticate at all.** Both shipped behind a green suite because every
  social test fakes the Socialite driver, and the fake honours whatever payload the test supplies —
  so a test asserting "X links when `confirmed_email` is present" passed against a driver that never
  sends one.

  `twitter` resolved to Socialite's **OAuth 1.0a** provider, which builds a League `TwitterServer`
  that wants `identifier`/`secret` and is handed `client_id`/`client_secret`: it threw before
  redirecting, so every X sign-in was a 500 on the first click. `linkedin` resolved to the **legacy**
  LinkedIn driver, whose projection is `id, firstName, lastName, profilePicture` with no
  `email_verified` in it at all, so LinkedIn completed the round trip and then silently refused to
  link or provision.

  A `DriverContractTest` now asserts what Socialite actually resolves for every shipped provider. It
  fails if either regression returns.

- **Configured `scopes` were never applied.** Every provider block declared them and nothing read
  them, so only the driver defaults were ever in effect. They are applied on redirect now, alongside
  a new `with` option — which is what carries Google's `hd` Workspace restriction and
  `prompt=select_account`, neither previously reachable.

- **An unknown provider slug returned a 500, not a 404.** `SocialRedirectAction` and
  `SocialCallbackAction` passed the route parameter straight to `SocialProvider::from()`, so any
  unrecognised value raised an uncaught `ValueError` on user-controlled input. Both now use
  `tryFrom()` and raise `NotFoundHttpException`.

- **X (Twitter) could never sign in.** The verification check only ever read `email_verified`, a claim
  X does not use. X returns the confirmed address itself as `confirmed_email` — Socialite already
  requests it via the `users.email` scope and `user.fields` — so every X login was treated as
  unverified. It is now trusted through its own claim.

## [0.1.0] - 2026-10-19

### Added

- Social sign-in for AuthKit on Laravel Socialite: Google, Apple, X, LinkedIn and PayPal behind one
  identity-provider seam, a registry so a sub-package can contribute its own, the `socials` table
  and model with encrypted tokens, browser and API callback flows sharing one resolution path, and
  the `laranail::authkit-social-login.install` command.

[Unreleased]: https://github.com/laranail/authkit-social-login/compare/v0.6.0...HEAD
[0.6.0]: https://github.com/laranail/authkit-social-login/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/laranail/authkit-social-login/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/laranail/authkit-social-login/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/laranail/authkit-social-login/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/laranail/authkit-social-login/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/laranail/authkit-social-login/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/laranail/authkit-social-login/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/laranail/authkit-social-login/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/laranail/authkit-social-login/releases/tag/v0.1.0
