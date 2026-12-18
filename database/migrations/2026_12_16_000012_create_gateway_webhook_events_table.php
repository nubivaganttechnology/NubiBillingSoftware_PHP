<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('gateway_webhook_events')) {
            Schema::create('gateway_webhook_events', function (Blueprint $table): void {
                $table->id();
                $table->string('gateway_provider', 32);
                $table->string('gateway_event_id', 191);
                $table->string('event_id_source', 32)->default('PAYLOAD_SHA256_FALLBACK');
                $table->string('event_type', 100);
                $table->string('external_order_id', 150)->nullable();
                $table->string('external_transaction_id', 150)->nullable();
                $table->uuid('subscription_payment_id')->nullable();
                $table->string('business_id', 100)->nullable();
                $table->char('payload_sha256', 64);
                $table->string('processing_status', 32);
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->string('response_code', 80)->nullable();
                $table->string('response_summary', 255)->nullable();
                $table->json('conflict_payload')->nullable();
                $table->unsignedInteger('delivery_count')->default(1);
                $table->dateTime('first_seen_at');
                $table->dateTime('last_seen_at');
                $table->dateTime('processed_at')->nullable();
                $table->timestamps();

                $table->unique(['gateway_provider', 'gateway_event_id'], 'gwe_provider_event_unique');
                $table->index('subscription_payment_id', 'gwe_payment_idx');
                $table->index(['gateway_provider', 'external_order_id'], 'gwe_gw_order_idx');
                $table->index(['processing_status', 'last_seen_at'], 'gwe_status_seen_idx');
                $table->index('business_id', 'gwe_biz_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gateway_webhook_events');
    }
};
