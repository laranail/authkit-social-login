<?php

declare(strict_types=1);

/**
 * The documentation standard, enforced.
 *
 * Adapted from `laranail/authkit`, where every rule here was broken at least once while every test
 * passed -- which is the whole argument for the file: a convention nobody enforces is a preference.
 */

/**
 * Every documentation page, keyed by its path relative to `docs/`.
 *
 * One level of subdirectory is collected too, so a page added under `docs/tools/` or
 * `docs/recipes/` is held to the same rules rather than slipping past a top-level glob.
 *
 * @return array<string, string>
 */
function documentationPages(): array
{
    $docs = dirname(__DIR__, 2) . '/docs';
    $pages = [];

    foreach ([...glob($docs . '/*.md'), ...glob($docs . '/*/*.md')] as $path) {
        $pages[substr($path, strlen($docs) + 1)] = $path;
    }

    // An exact count, not merely "not empty": a glob that stops matching would let every assertion
    // below pass having inspected nothing, and a page added or removed should be a decision someone
    // sees here. Measured 2026-12-09: 15 pages, none in a subdirectory.
    expect($pages)->toHaveCount(15);

    return $pages;
}

it('ends every documentation page at the index, once', function (): void {
    foreach (documentationPages() as $relative => $page) {
        $footer = '[← Docs index](' . str_repeat('../', substr_count($relative, '/') + 1) . 'README.md#documentation)';
        $contents = rtrim((string) file_get_contents($page));

        // The position the name claims, and exactly once: a footer with prose after it, or a page
        // carrying it twice, both read as a page that ends at the index and does not.
        expect($contents)->toEndWith($footer, "{$relative} must end with {$footer}")
            ->and(substr_count($contents, $footer))->toBe(1, "{$relative} must carry its footer once");
    }
});

it('links every documentation page from the README index', function (): void {
    $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');

    foreach (array_keys(documentationPages()) as $relative) {
        // toContain() is variadic, so a message passed to it becomes a second needle.
        expect(str_contains($readme, '](docs/' . $relative . ')'))->toBeTrue("README.md must link docs/{$relative}");
    }
});

it('gives every documentation page exactly one top-level heading', function (): void {
    foreach (documentationPages() as $relative => $page) {
        $h1 = 0;
        $inFence = false;

        foreach (explode("\n", (string) file_get_contents($page)) as $line) {
            // A `# comment` inside a fenced shell block is not a heading.
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $inFence = ! $inFence;

                continue;
            }

            if (! $inFence && str_starts_with($line, '# ')) {
                $h1++;
            }
        }

        expect($h1)->toBe(1, "{$relative} must have exactly one H1");
    }
});

it('documents every environment variable the config reads, and reads every one it documents', function (): void {
    $root = dirname(__DIR__, 2);

    // Names the config no longer reads, which the upgrade guide must still name so a reader knows
    // to delete them. Each is allowed on docs/upgrading.md only, and is checked below in both
    // directions, so an entry is a ceiling rather than a licence: it fails once the config reads the
    // name again or the guide stops naming it. Measured 2026-12-09: one name.
    $removed = [
        // `web.enabled` was replaced by AuthKit's `social-login` feature (#37).
        'AUTHKIT_SOCIAL_WEB_ENABLED',
    ];

    preg_match_all(
        "/env\(\s*(?:key:\s*)?'(AUTHKIT_[A-Z0-9_]+)'/",
        (string) file_get_contents($root . '/config/authkit-social-login.php'),
        $inConfig,
    );
    $inConfig = array_values(array_unique($inConfig[1]));

    // Non-vacuity: a regex that stopped matching would make both differences empty and pass.
    // Measured 2026-12-09: the config reads 38 names (35, plus the three for the API sign-in binding).
    // 53 on 2027-01-01, with the unlink confirmation switch.
    expect($inConfig)->toHaveCount(53);

    $documented = [];
    $prefixes = [];
    foreach ([...documentationPages(), 'README.md' => $root . '/README.md'] as $relative => $page) {
        $contents = (string) file_get_contents($page);

        // A whole name ends in a letter or digit. `AUTHKIT_GOOGLE_` and `AUTHKIT_GOOGLE_*` name a
        // provider's family of variables, and are checked as prefixes below instead.
        preg_match_all('/\b(AUTHKIT_[A-Z0-9_]*[A-Z0-9])\b/', $contents, $names);
        preg_match_all('/\b(AUTHKIT_[A-Z0-9_]*_)(?![A-Z0-9])/', $contents, $families);

        $names = $names[1];
        if ($relative === 'upgrading.md') {
            $names = array_diff($names, $removed);
        }

        $documented = [...$documented, ...$names];
        $prefixes = [...$prefixes, ...$families[1]];
    }

    $documented = array_values(array_unique($documented));
    $prefixes = array_values(array_unique($prefixes));

    expect($documented)->not->toBeEmpty()->and($prefixes)->not->toBeEmpty();

    expect(array_values(array_diff($inConfig, $documented)))->toBe([], 'read by config, undocumented');
    expect(array_values(array_diff($documented, $inConfig)))->toBe([], 'documented, not read by config');

    foreach ($prefixes as $prefix) {
        $members = array_filter($inConfig, fn (string $name): bool => str_starts_with($name, $prefix));
        expect($members)->not->toBeEmpty("the docs name the {$prefix}* family, and the config reads none of it");
    }

    $upgrading = (string) file_get_contents($root . '/docs/upgrading.md');
    foreach ($removed as $name) {
        expect(in_array($name, $inConfig, true))->toBeFalse("{$name} is read by config again; drop it from \$removed")
            ->and(str_contains($upgrading, $name))->toBeTrue("docs/upgrading.md no longer names {$name}; drop it from \$removed");
    }
});
