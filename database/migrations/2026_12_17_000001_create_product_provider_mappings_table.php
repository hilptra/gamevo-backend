<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_provider_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('provider', 64);
            $table->string('provider_product_code', 100);
            $table->string('provider_game_code', 64)->nullable();
            $table->char('provider_currency', 3)->default('IDR');
            $table->decimal('provider_cost', 12, 2)->nullable();
            $table->json('account_rules')->nullable();
            $table->unsignedSmallInteger('priority')->default(1);
            $table->boolean('is_active')->default(false);
            $table->timestamps();

            $table->unique(['product_id', 'provider'], 'product_provider_mappings_product_provider_unique');
            $table->index(['provider', 'is_active', 'product_id'], 'product_provider_mappings_provider_active_product_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_provider_mappings');
    }
};
