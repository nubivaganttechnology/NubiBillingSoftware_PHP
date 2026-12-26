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
        if (! Schema::hasTable('api_idempotency_keys')) {
            Schema::create('api_idempotency_keys', function (Blueprint $table) {
                $table->id();
                $table->string('user_id', 100);
                $table->string('business_id', 100);
                $table->string('operation', 64);
                $table->string('idempotency_key', 120);
                $table->char('request_hash', 64);
                $table->string('resource_id', 120)->nullable();
                $table->string('status', 20)->default('PROCESSING');
                $table->unsignedSmallInteger('response_status')->default(201);
                $table->json('response_payload')->nullable();
                $table->timestamps();

                $table->unique(
                    ['user_id', 'business_id', 'operation', 'idempotency_key'],
                    'api_idempotency_scope_unique'
                );
                $table->index(
                    ['business_id', 'operation', 'resource_id'],
                    'api_idempotency_resource_idx'
                );
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('api_idempotency_keys');
    }
};
