<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Support\Facades\Hash;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Contracts\ChosenPasswordsInterface;

// Removing a sign-in method from an account whose holder has a password asks for that password
// again, as connecting one does: a borrowed session must not be enough.

function chosenPasswordAccount(object $test, ?bool $chosen = true): User
{
    app()->instance(ChosenPasswordsInterface::class, new class($chosen) implements ChosenPasswordsInterface
    {
        public function __construct(private readonly ?bool $answer) {}

        public function record(Illuminate\Contracts\Auth\Authenticatable $user): void {}

        public function forget(Illuminate\Contracts\Auth\Authenticatable $user): void {}

        public function chosen(Illuminate\Contracts\Auth\Authenticatable $user): ?bool
        {
            return $this->answer;
        }
    });
    $user = User::factory()->create(['password' => Hash::make(TestCredentials::password())]);

    foreach (['google', 'x'] as $provider) {
        Social::query()->create(['socialable_type' => $user::class, 'socialable_id' => $user->getKey(), 'provider' => $provider, 'provider_id' => $provider . '-1']);
    }

    $test->actingAs($user);

    return $user;
}

it('keeps the link when the password has not been confirmed', function (): void {
    chosenPasswordAccount($this);

    $this->delete('/auth/user/social-accounts/google')->assertSessionHasErrors('provider');
    $this->deleteJson('/auth/user/social-accounts/google')->assertStatus(423);

    expect(Social::query()->count())->toBe(2);
});

it('keeps the link on a wrong password', function (): void {
    chosenPasswordAccount($this);

    $this->delete('/auth/user/social-accounts/google', ['password' => TestCredentials::password('other')])
        ->assertSessionHasErrors('provider');

    expect(Social::query()->count())->toBe(2);
});

it('removes the link with the password, or after a recent confirmation', function (string $proof): void {
    chosenPasswordAccount($this);

    if ($proof === 'session') {
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    $this->delete('/auth/user/social-accounts/google', $proof === 'body' ? ['password' => TestCredentials::password()] : [])
        ->assertSessionHasNoErrors();

    expect(Social::query()->count())->toBe(1);
})->with(['body', 'session']);

it('asks nothing of an account with no chosen password', function (): void {
    chosenPasswordAccount($this, chosen: false);

    $this->delete('/auth/user/social-accounts/google')->assertSessionHasNoErrors();

    expect(Social::query()->count())->toBe(1);
});

it('offers a password field on the connected accounts page', function (): void {
    chosenPasswordAccount($this);

    $this->get('/auth/user/social-accounts')->assertSee('name="password"', false);
});

// An account with nothing recorded, such as every migrated user, may well have chosen its password.

it('asks for the password when nothing records whether one was chosen', function (): void {
    chosenPasswordAccount($this, chosen: null);

    $this->deleteJson('/auth/user/social-accounts/google')->assertStatus(423);
    expect(Social::query()->count())->toBe(2);

    $this->delete('/auth/user/social-accounts/google', ['password' => TestCredentials::password()])
        ->assertSessionHasNoErrors();
    expect(Social::query()->count())->toBe(1);
});

it('asks nothing of an unrecorded account when that is switched off', function (): void {
    config()->set('laranail.authkit-social-login.unlink.confirm_unrecorded_password', false);
    chosenPasswordAccount($this, chosen: null);

    $this->delete('/auth/user/social-accounts/google')->assertSessionHasNoErrors();

    expect(Social::query()->count())->toBe(1);
});
