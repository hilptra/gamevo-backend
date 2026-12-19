<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX users_email_lower_trim_unique ON users (LOWER(TRIM(email)))');
            DB::statement('CREATE UNIQUE INDEX password_reset_tokens_email_lower_trim_unique ON password_reset_tokens (LOWER(TRIM(email)))');
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS password_reset_tokens_email_lower_trim_unique');
            DB::statement('DROP INDEX IF EXISTS users_email_lower_trim_unique');
        }
    }
};
