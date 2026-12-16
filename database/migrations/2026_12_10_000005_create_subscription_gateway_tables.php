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
        if (! Schema::hasTable('payment_gateway_configs')) {
            Schema::create('payment_gateway_configs', function (Blueprint $table): void {
                $table->id();
                $table->string('provider', 32)->unique('pgc_provider_unique');
                $table->string('display_name', 100);
                $table->boolean('is_enabled')->default(true);
                $table->unsignedInteger('priority')->default(10);
                $table->string('mode', 20)->default('SANDBOX');
                $table->string('updated_by', 100)->nullable();
                $table->timestamps();

                $table->index(['is_enabled', 'priority'], 'pgc_enabled_priority_idx');
            });
        }

        if (! Schema::hasTable('subscription_payment_attempts')) {
            Schema::create('subscription_payment_attempts', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('subscription_payment_id');
                $table->string('business_id', 100);
                $table->unsignedInteger('attempt_number');
                $table->string('gateway_provider', 32);
                $table->string('attempt_status', 32);
                $table->string('gateway_idempotency_key', 128)->unique('spa_gw_idem_unique');
                $table->string('external_order_id', 150)->nullable();
                $table->string('external_transaction_id', 150)->nullable();
                $table->string('failure_classification', 40)->nullable();
                $table->string('error_code', 80)->nullable();
                $table->string('error_message', 255)->nullable();
                $table->boolean('is_ambiguous')->default(false);
                $table->dateTime('reconciled_at')->nullable();
                $table->uuid('fallback_from_attempt_id')->nullable();
                $table->json('gateway_response_payload')->nullable();
                $table->timestamps();

                $table->unique(['subscription_payment_id', 'attempt_number'], 'spa_payment_attempt_unique');
                $table->index(['gateway_provider', 'external_order_id'], 'spa_gw_order_idx');
                $table->index(['business_id', 'attempt_status'], 'spa_biz_status_idx');

                $table->foreign('subscription_payment_id', 'spa_payment_fk')
                    ->references('id')
                    ->on('subscription_payments')
                    ->restrictOnDelete();
                $table->foreign('business_id', 'spa_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_payment_attempts');
        Schema::dropIfExists('payment_gateway_configs');
    }
};
