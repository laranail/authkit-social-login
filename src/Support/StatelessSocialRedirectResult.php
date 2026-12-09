<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

/** The start of a session-less social sign-in: the URL the client opens. */
final readonly class StatelessSocialRedirectResult
{
    public function __construct(
        public string $url,
    ) {}
}
