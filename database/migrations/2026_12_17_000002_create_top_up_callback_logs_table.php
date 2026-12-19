<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('top_up_callback_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 64);
            $table->string('ref_id', 64)->nullable();
            $table->string('provider_reference_id', 64)->nullable();
            $table->json('payload');
            $table->char('payload_fingerprint', 64);
            $table->boolean('signature_valid')->default(false);
            $table->string('source_ip', 45)->nullable();
            $table->boolean('processed')->default(false);
            $table->string('outcome', 64)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();

            $table->index(['provider', 'ref_id'], 'top_up_callback_logs_provider_ref_index');
            $table->index(['provider', 'ref_id', 'payload_fingerprint'], 'top_up_callback_logs_dedup_index');
            $table->index(['outcome', 'received_at'], 'top_up_callback_logs_outcome_received_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('top_up_callback_logs');
    }
};
