<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\ResolveSocialIdentityInterface;

// MySQL's default collations ignore accents, so a query for `josé@…` also finds `jose@…`. Those are
// two mailboxes, and the provider vouched for only one of them.

beforeEach(function (): void {
    $driver = DB::connection()->getDriverName();

    // MySQL and MariaDB fold accents with their default collation; SQLite is given one that does.
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        return;
    }

    if ($driver !== 'sqlite') {
        $this->markTestSkipped("{$driver} does not ignore accents by default.");
    }

    $fold = static fn (string $a, string $b): int => strcmp(
        strtr(mb_strtolower($a), ['é' => 'e']),
        strtr(mb_strtolower($b), ['é' => 'e']),
    );
    $pdo = DB::connection()->getPdo();
    method_exists($pdo, 'createCollation') ? $pdo->createCollation('accentless', $fold) : $pdo->sqliteCreateCollation('accentless', $fold);

    Schema::table('users', function (Blueprint $table): void {
        $table->dropUnique(['email']);
    });
    Schema::table('users', function (Blueprint $table): void {
        $table->string('email')->collation('accentless')->change();
    });
});

function signInWithAddress(string $email): ?Illuminate\Contracts\Auth\Authenticatable
{
    return app(ResolveSocialIdentityInterface::class)->execute(
        SocialProvider::GOOGLE,
        new ExternalIdentity(id: 'accent-google', email: $email, claims: ['email_verified' => true]),
        'web',
    );
}

it('does not take a differently spelled address for the account\'s own', function (): void {
    User::factory()->create(['email' => 'jose@example.com']);

    expect(User::query()->where('email', 'josé@example.com')->exists())->toBeTrue('the collation under test is not in force')
        ->and(signInWithAddress('josé@example.com'))->toBeNull()
        ->and(Social::query()->count())->toBe(0);
});

it('still links an address that differs only in letter case', function (): void {
    $user = User::factory()->create(['email' => 'Jose@Example.com']);

    expect(signInWithAddress('jose@example.com')?->getAuthIdentifier())->toBe($user->getKey());
});
