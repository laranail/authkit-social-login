<?php

declare(strict_types=1);

/*
 * The seams a sign-in passes through take an ExternalIdentity, so an OIDC claim set or a SAML
 * assertion can use them without pretending to be a Socialite user. A contract that names a Socialite
 * type ties every implementation, and every future protocol, back to OAuth through Socialite.
 */
it('keeps Socialite types out of every contract', function (): void {
    $contracts = glob(dirname(__DIR__, 2) . '/src/Contracts/*.php') ?: [];

    // A glob that stops matching would report a clean directory; nine contracts exist today.
    expect(count($contracts))->toBeGreaterThanOrEqual(9);

    $offenders = array_values(array_filter(
        $contracts,
        static fn (string $file): bool => str_contains((string) file_get_contents($file), 'Laravel\\Socialite'),
    ));

    expect(array_map('basename', $offenders))->toBe([]);
});
