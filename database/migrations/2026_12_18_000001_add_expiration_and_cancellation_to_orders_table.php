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
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
            DB::statement('ALTER TABLE orders ALTER COLUMN status TYPE VARCHAR(32)');
            DB::statement("ALTER TABLE orders ALTER COLUMN status SET DEFAULT 'pending'");
            DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('pending', 'paid', 'processing', 'success', 'failed', 'expired', 'cancelled'))");
        } else {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('status', 32)->default('pending')->change();
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('status');
            $table->timestamp('cancelled_at')->nullable()->after('expires_at');
            $table->string('cancellation_reason', 64)->nullable()->after('cancelled_at');

            $table->index(['status', 'expires_at'], 'orders_status_expires_at_index');
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_status_expires_at_index');
            $table->dropColumn(['expires_at', 'cancelled_at', 'cancellation_reason']);
        });

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
            DB::statement("UPDATE orders SET status = 'expired' WHERE status = 'cancelled'");
            DB::statement('ALTER TABLE orders ALTER COLUMN status TYPE VARCHAR(32)');
            DB::statement("ALTER TABLE orders ALTER COLUMN status SET DEFAULT 'pending'");
            DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('pending', 'paid', 'processing', 'success', 'failed', 'expired'))");
        }
    }
};
