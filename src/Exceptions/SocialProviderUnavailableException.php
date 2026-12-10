<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Exceptions;

use Throwable;
use RuntimeException;

/**
 * The provider could not be reached, or answered the code exchange with a server error.
 *
 * Kept apart from a refused sign-in on purpose. A refusal is about the account and answers 422; an
 * outage is about the provider, answers 503, and tells the user to try again rather than that their
 * account cannot be used. Until 2026-12 a `ConnectException` or a 5xx from the token endpoint
 * escaped the callback as a 500.
 */
final class SocialProviderUnavailableException extends RuntimeException
{
    public function __construct(public readonly string $provider, ?Throwable $previous = null)
    {
        parent::__construct(
            message: sprintf('The [%s] sign-in provider could not be reached.', $provider),
            previous: $previous,
        );
    }
}
