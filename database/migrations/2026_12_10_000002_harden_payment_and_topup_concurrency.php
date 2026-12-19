<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('snap_requested_at')->nullable()->after('snap_token');
        });

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE top_up_transactions DROP CONSTRAINT IF EXISTS top_up_transactions_status_check');
            DB::statement('ALTER TABLE top_up_transactions ALTER COLUMN status TYPE VARCHAR(32)');
            DB::statement("ALTER TABLE top_up_transactions ALTER COLUMN status SET DEFAULT 'pending'");
            DB::statement("ALTER TABLE top_up_transactions ADD CONSTRAINT top_up_transactions_status_check CHECK (status IN ('pending', 'in_flight', 'reconciling', 'success', 'failed'))");
        } else {
            Schema::table('top_up_transactions', function (Blueprint $table) {
                $table->string('status', 32)->default('pending')->change();
            });
        }

        Schema::table('top_up_transactions', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->unique('top_up_transactions_idempotency_key_unique')->after('provider_reference_id');
            $table->timestamp('submitted_at')->nullable()->after('attempt_count');
            $table->boolean('reconciliation_required')->default(false)->after('submitted_at');

            $table->index(['status', 'reconciliation_required'], 'top_up_transactions_status_reconciliation_index');
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        Schema::table('top_up_transactions', function (Blueprint $table) {
            $table->dropIndex('top_up_transactions_status_reconciliation_index');
            $table->dropUnique('top_up_transactions_idempotency_key_unique');
            $table->dropColumn([
                'idempotency_key',
                'submitted_at',
                'reconciliation_required',
            ]);
        });

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE top_up_transactions DROP CONSTRAINT IF EXISTS top_up_transactions_status_check');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('snap_requested_at');
        });
    }
};
