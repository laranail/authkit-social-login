# Testing

Install development dependencies from this checkout, then run the same sequential command used
by CI:

```bash
composer install
XDEBUG_MODE=off vendor/bin/pest --colors=never --no-coverage
composer pint
```

`composer pint-fix` formats PHP before a push. `composer test` currently requests parallel mode;
the explicit command above is the CI reproduction command. Default local tests use SQLite.
GitHub Actions runs PHP 8.5 with lowest and stable dependencies, PHP 8.5 jobs against MySQL, MariaDB
and PostgreSQL, and an informational PHP 8.6 job that may fail without blocking a merge (Laravel 13
supports PHP 8.3 to 8.5 only). Coverage is disabled throughout. Server database jobs run
sequentially; no local database installation is required.

Provider tests mock remote HTTP responses, including real Socialite driver parsing. They cover
verified-email boundaries, linked identities, explicit linking, rejection, configuration and
installer behavior. They do not contact live providers. Verify credentials, provider approval,
callbacks and session/cookie handling with a provider test app on your deployed origin.

`tests/Feature/AppleFormPostCallbackTest.php` drives Sign in with Apple through the browser routes:
the redirect, then Apple's `form_post` callback with an RS256 identity token. It generates the RSA key
pair when it runs and publishes it as a JWK. The token endpoint is answered by a Guzzle mock handler
passed in `services.apple.guzzle`, and the keys endpoint by the `socialite:Apple-JWKSet` cache entry the
driver reads before it would fetch. It needs `socialiteproviders/apple` 6.1 or later, the package's
floor: 5.x checked neither a token's audience nor its nonce. The package also refuses
`lcobucci/jwt` before 4.2: apple 6.1 reads `HasClaimWithValue`, which 4.2 introduced, although its own
constraint still admits 4.1.5, so a lowest install would answer every Apple callback with a 500. It
refuses `firebase/php-jwt` before 7.0.5 too: older releases encode an RSA public key that OpenSSL 4
rejects. `tests/Architecture/DependencyFloorsTest.php` holds these entries.

## Package guard coverage

The normal sequential command collects `tests/Architecture` as well as feature tests:

- `AssertsNoFacadeCalls` scans all package classes with a file-count floor. Providers are the
  composition root. Retained static/framework bridges have a reason beside the exact call;
  there is no whole-file allowlist. New hidden service dependencies fail the scan.
- `AssertsDriverContract` rejects bare package config reads in source and routes. Driver tests
  resolve the actual configured guards, issuers, providers or frontend stacks; these checks do
  not replace a manager with a mock.
- Published-config tests use application files and the package's actual load path, not a config
  value planted by the harness. Core, preset and OAuth use Laravel's config bootstrap; social
  exercises the package-tools published override bridge.
- `AssertsNoStateLeak` runs two distinct request identities/mounts in one container, retaining
  singletons and statics while flushing scoped instances. The first marker must be observed and
  cannot leak into the second request.
- The credential guard still scans the full test tree, with runtime-generated secrets.
- `BaselineAdmissibilityTest` refuses any `phpstan-baseline.neon` entry whose identifier means the
  code cannot work as written (an undefined variable, a missing class or method, unreachable code).
- `DocumentationStandardTest` holds `docs/` to the documentation standard: an exact page count,
  the index footer as each page's last line, a README link to every page, one H1 per page, and
  every `AUTHKIT_*` name the config reads documented, with nothing documented that it does not
  read. Removed names may appear on [Upgrading](upgrading.md) only.

Static analysis is Larastan at level 8 over `src/` and `database/`. Run it with `composer analyse`.
The baseline may shrink but never grow: CI fails when it gains an entry, so fix a new finding rather
than regenerating the baseline over it.

For a focused run:

```bash
XDEBUG_MODE=off vendor/bin/pest --colors=never --no-coverage tests/Architecture tests/Feature/DriverContractTest.php tests/Feature/RequestStateIsolationTest.php tests/Feature/PublishedConfigOverrideTest.php
```

Resolve actions, controllers and rules through Laravel's container so their constructor contracts
are supplied. Manual construction and subclasses with their own constructors must supply or
forward those dependencies. Public execution methods and static compatibility APIs keep their
existing signatures, except `StatelessSocialCallbackInterface::execute()`, which takes its input as
a parameter from 0.2.0 (see [Upgrading](upgrading.md)). Drive it with a
`StatelessSocialCallbackInput`, not a request bound in the container.

---

[← Docs index](../README.md#documentation)
