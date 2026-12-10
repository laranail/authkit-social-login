<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Exceptions;

use RuntimeException;

/**
 * A provider identified an account that has a second factor enrolled, so no token was issued.
 *
 * Thrown rather than returned so that the contract's return type does not change, and so that a
 * caller written before this existed fails instead of receiving a token: a provider sign-in is a
 * first factor, the way a password is, and stops at the challenge as a password does.
 *
 * `$challenge` is the `data` of the token API's `202 mfa_required` response, from AuthKit's
 * `Actions\StartTwoFactorChallenge`; the client answers it at `POST /api/auth/two-factor/challenge`.
 */
final class SecondFactorRequired extends RuntimeException
{
    /** @param array<string, int|string> $challenge */
    public function __construct(public readonly array $challenge)
    {
        parent::__construct('A second factor is required to finish this sign-in.');
    }
}
