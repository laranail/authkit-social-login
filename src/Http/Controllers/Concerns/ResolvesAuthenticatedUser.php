<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Http\Controllers\Concerns;

use LogicException;
use Illuminate\Http\Request;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Resolves the authenticated user, and says out loud that it cannot be null.
 *
 * The connect and linked-accounts routes sit behind authentication middleware, so
 * `$request->user()` cannot return null there -- but it is typed `?Authenticatable`, and nothing in
 * the code said the routes guarantee otherwise. A misrouted controller would have become a
 * TypeError inside an action rather than a diagnosable failure at the edge.
 *
 * The only way the null arises is a route registered without that middleware, which is a
 * misconfiguration rather than an unauthenticated request: so this is a 500 naming the route, not a
 * 401 that would present a packaging bug as a credentials problem.
 *
 * Mirrors `laranail/authkit`'s trait of the same name, which is not in the authkit release this
 * package resolves (`^0.1.2`). Use that one instead once a tagged authkit ships it.
 */
trait ResolvesAuthenticatedUser
{
    protected function authenticatedUser(Request $request, ?string $guard = null): Authenticatable
    {
        $user = $request->user($guard);

        if ($user === null) {
            throw new LogicException(sprintf(
                'laranail/authkit-social-login expected an authenticated user on [%s]. The route must '
                . 'be registered behind authentication middleware.',
                $request->route()?->getName() ?? $request->path(),
            ));
        }

        return $user;
    }
}
