<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'orders_created_at_id_index');
            $table->index(['status', 'created_at', 'id'], 'orders_status_created_at_id_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'payments_created_at_id_index');
            $table->index(['status', 'created_at', 'id'], 'payments_status_created_at_id_index');
        });

        Schema::table('top_up_transactions', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'top_up_tx_created_at_id_index');
        });

        Schema::table('admin_audit_logs', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'admin_audit_logs_created_id_index');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'users_created_at_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_created_at_id_index');
        });

        Schema::table('admin_audit_logs', function (Blueprint $table) {
            $table->dropIndex('admin_audit_logs_created_id_index');
        });

        Schema::table('top_up_transactions', function (Blueprint $table) {
            $table->dropIndex('top_up_tx_created_at_id_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_status_created_at_id_index');
            $table->dropIndex('payments_created_at_id_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_status_created_at_id_index');
            $table->dropIndex('orders_created_at_id_index');
        });
    }
};
