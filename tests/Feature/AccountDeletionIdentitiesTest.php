<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Support\Facades\Event;
use Simtabi\Laranail\AuthKit\Events\AccountDeleting;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

// A deleted account's identities outlived it, with their provider tokens. Where the account key is
// used again, the new account inherits the old one's way in.

function linkTo(User $user, string $providerId): Social
{
    return Social::query()->create([
        'socialable_type' => $user::class,
        'socialable_id'   => $user->getKey(),
        'provider'        => 'google',
        'provider_id'     => $providerId,
        'token'           => TestCredentials::secret('provider'),
    ]);
}

it('removes an account\'s identities when the account is deleted', function (): void {
    $leaving = User::factory()->create();
    $staying = User::factory()->create();
    linkTo($leaving, 'leaving-google');
    $kept = linkTo($staying, 'staying-google');

    Event::dispatch(new AccountDeleting($leaving::class, (string) $leaving->getKey()));

    expect(Social::query()->pluck('id')->all())->toBe([$kept->getKey()]);
});
