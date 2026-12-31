<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Simtabi\Laranail\AuthKit\Social\Support\SocialWebRoutes;

// A preset mount with its own host serves its social routes on that host only.

/** @return list<RoutingRoute> the routes registered for the mount */
function registerSocialMount(array $mount): array
{
    (new ReflectionMethod(SocialWebRoutes::class, 'registerMount'))->invoke(null, $mount, ['web'], 'No\\Preset');

    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        static fn (RoutingRoute $route): bool => str_starts_with((string) $route->getAction('as'), $mount['name']),
    ));
}

it('registers a mount with a domain on that domain', function (): void {
    $routes = registerSocialMount(['guard' => 'web', 'prefix' => '', 'name' => 'staff.', 'domain' => 'admin.example.test']);

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        expect($route->getDomain())->toBe('admin.example.test');
    }
});

it('registers a mount without a domain for every host', function (): void {
    $routes = registerSocialMount(['guard' => 'web', 'prefix' => 'staff', 'name' => 'plain.']);

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        expect($route->getDomain())->toBeNull();
    }
});
