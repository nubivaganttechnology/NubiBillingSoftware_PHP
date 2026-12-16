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
        if (! Schema::hasTable('stock_transfers')) {
            Schema::create('stock_transfers', function (Blueprint $table) {
                $table->string('id', 100)->primary();
                $table->string('document_path', 500)->nullable();
                $table->string('business_id', 100)->index();
                $table->string('outlet_id', 100)->nullable()->index();
                $table->string('tenant_id', 100)->nullable()->index();
                $table->string('transfer_number', 64)->index();
                $table->string('source_type', 32)->index();
                $table->string('source_location_id', 100)->index();
                $table->string('source_outlet_id', 100)->nullable()->index();
                $table->string('destination_type', 32)->index();
                $table->string('destination_location_id', 100)->index();
                $table->string('destination_outlet_id', 100)->nullable()->index();
                $table->string('status', 32)->default('IN_TRANSIT')->index();
                $table->tinyInteger('is_deleted')->default(0)->index();
                $table->string('dispatched_by', 100)->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->string('received_by', 100)->nullable();
                $table->timestamp('received_at')->nullable();
                $table->string('cancelled_by', 100)->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'status', 'is_deleted'], 'idx_stock_transfers_bus_status');
                $table->index(['business_id', 'source_location_id', 'status'], 'idx_stock_transfers_src');
                $table->index(['business_id', 'destination_location_id', 'status'], 'idx_stock_transfers_dst');
            });
        }

        if (Schema::hasTable('stock_balances')) {
            Schema::table('stock_balances', function (Blueprint $table) {
                if (! Schema::hasColumn('stock_balances', 'location_type')) {
                    $table->string('location_type', 32)->nullable()->index();
                }
                if (! Schema::hasColumn('stock_balances', 'location_id')) {
                    $table->string('location_id', 100)->nullable()->index();
                }
                if (! Schema::hasColumn('stock_balances', 'rack_id')) {
                    $table->string('rack_id', 100)->nullable();
                }
            });
        }

        if (Schema::hasTable('inventory_batches')) {
            Schema::table('inventory_batches', function (Blueprint $table) {
                if (! Schema::hasColumn('inventory_batches', 'storage_type')) {
                    $table->string('storage_type', 32)->nullable()->index();
                }
                if (! Schema::hasColumn('inventory_batches', 'storage_location_id')) {
                    $table->string('storage_location_id', 100)->nullable()->index();
                }
                if (! Schema::hasColumn('inventory_batches', 'rack_id')) {
                    $table->string('rack_id', 100)->nullable();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('inventory_batches')) {
            Schema::table('inventory_batches', function (Blueprint $table) {
                foreach (['storage_type', 'storage_location_id', 'rack_id'] as $col) {
                    if (Schema::hasColumn('inventory_batches', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('stock_balances')) {
            Schema::table('stock_balances', function (Blueprint $table) {
                foreach (['location_type', 'location_id', 'rack_id'] as $col) {
                    if (Schema::hasColumn('stock_balances', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('stock_transfers');
    }
};
