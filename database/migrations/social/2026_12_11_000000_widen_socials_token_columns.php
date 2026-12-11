<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * The token columns hold the encrypted token, not the token.
 *
 * `Social` casts `token` and `refresh_token` as `encrypted`, so each column stores Laravel's
 * encrypted payload: about 1.8 times the token plus 175 characters. `string(4000)` therefore held
 * tokens of up to 2,143 characters. A longer one, such as a Microsoft Entra access token carrying
 * group claims, is refused by MySQL in strict mode and by PostgreSQL, and the sign-in fails. SQLite
 * stores it anyway, which is why a SQLite suite never sees the limit.
 *
 * A new migration rather than an edit to the create migration, so installs that already ran it are
 * widened too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('socials', function (Blueprint $table): void {
            // change() drops every modifier it does not restate, so nullable is restated.
            $table->text('token')->nullable()->change();
            $table->text('refresh_token')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Narrowing would cut or refuse a stored token, and a cut ciphertext cannot be decrypted.
        foreach (['token', 'refresh_token'] as $column) {
            $longest = (int) DB::table('socials')->max(DB::raw("length({$column})"));

            if ($longest > 4000) {
                throw new RuntimeException(
                    "socials.{$column} holds a value of {$longest} characters, longer than the string(4000) "
                    . 'column this would restore. Clear those links, or leave the migration in place.',
                );
            }
        }

        Schema::table('socials', function (Blueprint $table): void {
            $table->string('token', 4000)->nullable()->change();
            $table->string('refresh_token', 4000)->nullable()->change();
        });
    }
};
