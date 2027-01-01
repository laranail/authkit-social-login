<?php

declare(strict_types=1);

/*
 * The `conflict` entries close holes in our dependencies' own constraints. A lowest install is the
 * only place their absence shows, so their presence is asserted on every install.
 */
it('refuses a dependency release that breaks Sign in with Apple', function (string $package, string $floor): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['conflict'][$package] ?? null)->toBe('<' . $floor);
})->with([
    'jwt claims apple reads'      => ['lcobucci/jwt', '4.2'],
    'clock jwt 5 accepts'         => ['lcobucci/clock', '3.0'],
    'RSA keys OpenSSL 4 can read' => ['firebase/php-jwt', '7.0.5'],
]);
