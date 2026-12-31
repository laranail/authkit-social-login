<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

it('keeps the provider tokens out of a serialised identity', function (): void {
    $user = User::factory()->create();
    $token = TestCredentials::secret('provider');
    $social = Social::query()->create([
        'socialable_type' => $user::class,
        'socialable_id'   => $user->getKey(),
        'provider'        => 'google',
        'provider_id'     => 'token-google',
        'token'           => $token,
        'refresh_token'   => $token,
    ]);

    expect($social->fresh()->toJson())->not->toContain($token)
        ->and($social->fresh()->token)->toBe($token);
});
