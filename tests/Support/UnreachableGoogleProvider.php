<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Tests\Support;

use Throwable;
use LogicException;
use Laravel\Socialite\Two\GoogleProvider;

/** A Google driver whose code exchange fails the way the network or the provider fails. */
final class UnreachableGoogleProvider extends GoogleProvider
{
    public static ?Throwable $failure = null;

    public function user()
    {
        throw self::$failure ?? new LogicException('No failure configured.');
    }
}
