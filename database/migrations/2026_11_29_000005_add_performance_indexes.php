<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations for high-throughput performance optimization.
     */
    public function up(): void
    {
        // 1. Composite FIFO index for inventory_batches
        if (Schema::hasTable('inventory_batches')) {
            try {
                Schema::table('inventory_batches', function (Blueprint $table) {
                    $table->index(['business_id', 'outlet_id', 'product_id', 'remaining_quantity'], 'idx_batches_fifo_lookup');
                });
            } catch (\Exception $e) {
                // Index may already exist
            }
        }

        // 2. Composite index on service_recipe_items
        if (Schema::hasTable('service_recipe_items')) {
            try {
                Schema::table('service_recipe_items', function (Blueprint $table) {
                    $table->index(['recipe_id', 'consumed_product_id'], 'idx_sri_recipe_product');
                });
            } catch (\Exception $e) {
                // Index may already exist
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('inventory_batches')) {
            try {
                Schema::table('inventory_batches', function (Blueprint $table) {
                    $table->dropIndex('idx_batches_fifo_lookup');
                });
            } catch (\Exception $e) {}
        }

        if (Schema::hasTable('service_recipe_items')) {
            try {
                Schema::table('service_recipe_items', function (Blueprint $table) {
                    $table->dropIndex('idx_sri_recipe_product');
                });
            } catch (\Exception $e) {}
        }
    }
};
