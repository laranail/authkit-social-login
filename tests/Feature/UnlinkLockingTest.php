<?php

declare(strict_types=1);

use Workbench\App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Events\QueryExecuted;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\AuthKit\Social\Services\SocialAccountService;

// Two unlinks racing for a person's last two providers must not both see "one other remains".
// SQLite takes no row locks, so what is held here is the shape that makes the lock work: the
// account row is read first, and the check and the delete run in that same transaction.

it('checks and removes a link inside one transaction, locking the account first', function (): void {
    $user = User::factory()->create();

    foreach (['google', 'x'] as $provider) {
        Social::query()->create(['socialable_type' => $user::class, 'socialable_id' => $user->getKey(), 'provider' => $provider, 'provider_id' => $provider . '-1']);
    }

    $outside = DB::transactionLevel();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, DB::transactionLevel()];
    });

    expect(app(SocialAccountService::class)->unlink($user, SocialProvider::GOOGLE))->toBeTrue();

    $inside = array_values(array_filter($queries, static fn (array $query): bool => $query[1] > $outside));

    expect($inside[0][0] ?? '')->toContain(DB::connection()->getQueryGrammar()->wrapTable('users'))
        ->and(array_filter($inside, static fn (array $query): bool => str_starts_with($query[0], 'delete')))->not->toBeEmpty()
        ->and(array_filter($inside, static fn (array $query): bool => str_starts_with($query[0], 'select') && str_contains($query[0], 'social')))->not->toBeEmpty();
});
