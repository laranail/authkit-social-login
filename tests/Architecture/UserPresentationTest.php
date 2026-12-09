<?php

declare(strict_types=1);

/**
 * AuthKit's `presentUser()` strips the stored credentials -- the encrypted two-factor secret and
 * recovery codes among them -- that a model's own `$hidden` usually does not list. A callback that
 * puts the model straight into a JSON response sends them to the client.
 */
it('sends every response\'s user through AuthKit\'s presenter', function (): void {
    $files = array_filter(
        iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'))),
        static fn (SplFileInfo $file): bool => $file->getExtension() === 'php',
    );

    // Assert the size of what was inspected: a path that stops resolving must fail, not report clean.
    expect(count($files))->toBeGreaterThanOrEqual(30);

    $raw = [];

    foreach ($files as $file) {
        foreach (file($file->getPathname()) as $number => $line) {
            if (preg_match('/[\'"]user[\'"]\s*=>\s*\$/', $line) === 1 && preg_match('/presentUser\(|->present\(/', $line) !== 1) {
                $raw[] = $file->getFilename() . ':' . ($number + 1) . ' ' . trim($line);
            }
        }
    }

    expect($raw)->toBe([]);
});
