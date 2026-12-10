<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

/**
 * The start of a session-less social sign-in: the URL the client opens, and what it must keep.
 *
 * `state` and `binding` are both set, or -- when the application has turned the binding off -- both
 * null. The client posts both back with the provider's `code`; the binding is the secret half, which
 * never appears in the URL.
 */
final readonly class StatelessSocialRedirectResult
{
    public function __construct(
        public string $url,
        public ?string $state = null,
        public ?string $binding = null,
    ) {}
}
