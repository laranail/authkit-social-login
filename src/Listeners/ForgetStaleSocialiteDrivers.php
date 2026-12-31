<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Listeners;

use Closure;
use Illuminate\Support\Manager;
use Illuminate\Http\Request;
use Laravel\Socialite\SocialiteManager;
use Laravel\Socialite\Two\AbstractProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;

/**
 * Drops, after each request, the Socialite drivers that would carry it into the next one.
 *
 * Socialite builds one driver per provider and keeps it for the life of the process. That driver
 * keeps the request it was built with and, once `user()` has resolved somebody, returns that person
 * again without reading the request or checking `state`. In a long-running worker the next callback
 * was therefore signed in as whoever completed the previous one.
 *
 * Only a driver that resolved somebody, or that holds the request just handled, is dropped. A driver
 * an application configured itself and has not used that way is kept.
 */
final class ForgetStaleSocialiteDrivers
{
    public function __construct(private Application $app) {}

    public function handle(RequestHandled $event): void
    {
        if (! $this->app->resolved(SocialiteFactory::class)) {
            return;
        }

        $socialite = $this->app->make(SocialiteFactory::class);

        if (! $socialite instanceof SocialiteManager) {
            return;
        }

        // Read from the property, not getDrivers(), so a partial test double of the manager answers too.
        $drivers = Closure::bind(fn (): array => $this->drivers, $socialite, Manager::class)();

        foreach ($drivers as $name => $driver) {
            if ($driver instanceof AbstractProvider && $this->isStale($driver, $event->request)) {
                Closure::bind(function () use ($name): void {
                    unset($this->drivers[$name]);
                }, $socialite, Manager::class)();
            }
        }
    }

    private function isStale(AbstractProvider $driver, Request $handled): bool
    {
        return Closure::bind(
            fn (): bool => $this->user !== null || $this->request === $handled,
            $driver,
            AbstractProvider::class,
        )();
    }
}
