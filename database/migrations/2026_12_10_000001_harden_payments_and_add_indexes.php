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

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_status_check');
            DB::statement("UPDATE payments SET status = 'paid' WHERE status = 'settlement'");
            DB::statement("UPDATE payments SET status = 'expired' WHERE status = 'expire'");
            DB::statement("UPDATE payments SET status = 'cancelled' WHERE status = 'cancel'");
            DB::statement("UPDATE payments SET status = 'failed' WHERE status = 'deny'");
            DB::statement('ALTER TABLE payments ALTER COLUMN status TYPE VARCHAR(32)');
            DB::statement("ALTER TABLE payments ALTER COLUMN status SET DEFAULT 'pending'");
            DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_status_check CHECK (status IN ('pending', 'paid', 'challenged', 'failed', 'cancelled', 'expired', 'refunded'))");
        } else {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('status', 32)->default('pending')->change();
            });
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('attempt_number')->default(1)->after('order_id');
            $table->string('provider_status', 32)->nullable()->after('status');
            $table->string('fraud_status', 32)->nullable()->after('provider_status');
            $table->string('snap_token')->nullable()->after('midtrans_transaction_id');
            $table->timestamp('snap_expires_at')->nullable()->after('snap_token');

            $table->index('order_id', 'payments_order_id_index');
            $table->unique(['order_id', 'attempt_number'], 'payments_order_attempt_unique');
        });

        // Enforce at most one active (pending, paid, challenged) payment per order.
        // Supported natively by both PostgreSQL and SQLite 3.8+.
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement("CREATE UNIQUE INDEX payments_one_active_per_order_unique ON payments (order_id) WHERE status IN ('pending', 'paid', 'challenged')");
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'orders_user_created_at_index');
            $table->index('status', 'orders_status_index');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->index(['game_id', 'is_active', 'sort_order'], 'products_game_active_sort_index');
        });

        Schema::table('top_up_transactions', function (Blueprint $table) {
            $table->unique('order_id', 'top_up_transactions_order_id_unique');
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        Schema::table('top_up_transactions', function (Blueprint $table) {
            $table->dropUnique('top_up_transactions_order_id_unique');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_game_active_sort_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_user_created_at_index');
            $table->dropIndex('orders_status_index');
        });

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS payments_one_active_per_order_unique');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_order_attempt_unique');
            $table->dropIndex('payments_order_id_index');
            $table->dropColumn([
                'attempt_number',
                'provider_status',
                'fraud_status',
                'snap_token',
                'snap_expires_at',
            ]);
        });

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_status_check');
        }
    }
};
