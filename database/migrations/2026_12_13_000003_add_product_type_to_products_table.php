<?php

use App\Enums\ProductType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('product_type', 32)
                ->default(ProductType::CURRENCY->value)
                ->after('base_price');

            $table->index('product_type', 'products_product_type_index');
            $table->index(
                ['game_id', 'is_active', 'product_type', 'sort_order'],
                'products_game_active_type_sort_index'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            $allowedValues = implode("', '", ProductType::values());

            DB::statement(
                "ALTER TABLE products ADD CONSTRAINT products_product_type_check CHECK (product_type IN ('{$allowedValues}'))"
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_product_type_check');
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_game_active_type_sort_index');
            $table->dropIndex('products_product_type_index');
            $table->dropColumn('product_type');
        });
    }
};
