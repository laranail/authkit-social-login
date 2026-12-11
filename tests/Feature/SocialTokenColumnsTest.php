<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Workbench\App\Models\User;
use Illuminate\Support\Facades\Schema;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Contracts\CreateSocialAccountActionInterface;

/*
 * The token columns store the `encrypted` cast's payload, which is about 1.8 times the token. A
 * string(4000) column held tokens up to 2,143 characters; MySQL and PostgreSQL refused longer ones.
 */
function widenMigration(): object
{
    return require dirname(__DIR__, 2) . '/database/migrations/social/2026_12_11_000000_widen_socials_token_columns.php';
}

it('declares both token columns as text, so no length limit applies', function (string $column): void {
    $declared = collect(Schema::getColumns('socials'))->firstWhere('name', $column);

    // A protocol without OAuth tokens links with none, so the widened column must stay nullable.
    expect(Schema::getColumnType('socials', $column))->toBe('text')
        ->and($declared['nullable'] ?? null)->toBeTrue();
})->with(['token', 'refresh_token']);

it('stores and reads back a token longer than string(4000) held once encrypted', function (): void {
    $long = Str::random(3000);
    $refresh = Str::random(2500);

    app(CreateSocialAccountActionInterface::class)->execute(
        User::factory()->create(),
        SocialProvider::GOOGLE,
        new ExternalIdentity(id: 'entra-1', email: 'esi@example.com', token: $long, refreshToken: $refresh),
    );

    $stored = Social::query()->where('provider_id', 'entra-1')->sole();

    // The payload really is past the old limit, so this case tests what it says.
    expect(strlen((string) $stored->getRawOriginal('token')))->toBeGreaterThan(4000)
        ->and($stored->token)->toBe($long)
        ->and($stored->refresh_token)->toBe($refresh);
});

it('narrows back on rollback when every stored token still fits', function (): void {
    widenMigration()->down();

    expect(Schema::getColumnType('socials', 'token'))->not->toBe('text');

    widenMigration()->up();

    expect(Schema::getColumnType('socials', 'token'))->toBe('text');
});

it('refuses to roll back over a token the narrow column could not hold', function (): void {
    app(CreateSocialAccountActionInterface::class)->execute(
        User::factory()->create(),
        SocialProvider::GOOGLE,
        new ExternalIdentity(id: 'entra-2', email: 'kojo@example.com', token: Str::random(3000)),
    );

    expect(fn () => widenMigration()->down())->toThrow(RuntimeException::class, 'socials.token holds a value of');
    expect(Schema::getColumnType('socials', 'token'))->toBe('text');
});

it('keeps one link per provider identity after the columns are widened', function (): void {
    // SQLite widens by rebuilding the table; the unique index must survive the rebuild.
    $unique = collect(Schema::getIndexes('socials'))
        ->first(fn (array $index): bool => $index['unique'] && $index['columns'] === ['provider', 'provider_id']);

    expect($unique)->not->toBeNull();
});
