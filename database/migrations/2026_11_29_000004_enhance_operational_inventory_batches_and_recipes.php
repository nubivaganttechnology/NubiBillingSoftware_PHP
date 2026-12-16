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
        // 1. purchase_bill_items enhancement
        if (Schema::hasTable('purchase_bill_items')) {
            Schema::table('purchase_bill_items', function (Blueprint $table) {
                if (!Schema::hasColumn('purchase_bill_items', 'variant_id')) {
                    $table->string('variant_id', 100)->nullable()->after('product_id')->index();
                }
            });
        }

        // 2. invoice_items enhancement
        if (Schema::hasTable('invoice_items')) {
            Schema::table('invoice_items', function (Blueprint $table) {
                if (!Schema::hasColumn('invoice_items', 'variant_id')) {
                    $table->string('variant_id', 100)->nullable()->after('product_id')->index();
                }
                if (!Schema::hasColumn('invoice_items', 'effective_base_unit_cost')) {
                    $table->bigInteger('effective_base_unit_cost')->nullable()->after('base_quantity');
                }
            });
        }

        // 3. inventory_batches enhancement
        if (Schema::hasTable('inventory_batches')) {
            Schema::table('inventory_batches', function (Blueprint $table) {
                if (!Schema::hasColumn('inventory_batches', 'variant_id')) {
                    $table->string('variant_id', 100)->nullable()->after('product_id');
                }
                if (!Schema::hasColumn('inventory_batches', 'batch_number')) {
                    $table->string('batch_number', 100)->nullable()->after('variant_id');
                }
                if (!Schema::hasColumn('inventory_batches', 'cost_per_base_unit')) {
                    $table->bigInteger('cost_per_base_unit')->nullable()->after('batch_number');
                }
                if (!Schema::hasColumn('inventory_batches', 'initial_quantity')) {
                    $table->decimal('initial_quantity', 12, 3)->default(0.000)->after('cost_per_base_unit');
                }
                if (!Schema::hasColumn('inventory_batches', 'remaining_quantity')) {
                    $table->decimal('remaining_quantity', 12, 3)->default(0.000)->after('initial_quantity');
                }
                if (!Schema::hasColumn('inventory_batches', 'mfg_date')) {
                    $table->date('mfg_date')->nullable()->after('remaining_quantity');
                }
                if (!Schema::hasColumn('inventory_batches', 'exp_date')) {
                    $table->date('exp_date')->nullable()->after('mfg_date');
                }
            });
        }

        // 4. service_recipes table (Salon & Hotel BOM support)
        if (!Schema::hasTable('service_recipes')) {
            Schema::create('service_recipes', function (Blueprint $table) {
                $table->string('id', 100)->primary();
                $table->string('business_id', 100)->index();
                $table->string('service_product_id', 100)->index();
                $table->string('service_variant_id', 100)->nullable()->index();
                $table->string('name', 255);
                $table->text('description')->nullable();
                $table->string('status', 50)->default('ACTIVE')->index();
                $table->boolean('is_deleted')->default(false)->index();
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }

        // 5. service_recipe_items table
        if (!Schema::hasTable('service_recipe_items')) {
            Schema::create('service_recipe_items', function (Blueprint $table) {
                $table->string('id', 100)->primary();
                $table->string('recipe_id', 100)->index();
                $table->string('consumed_product_id', 100)->index();
                $table->string('consumed_variant_id', 100)->nullable()->index();
                $table->decimal('consumed_quantity', 12, 3)->default(0.000);
                $table->string('unit_id', 64);
                $table->decimal('conversion_factor', 16, 6)->default(1.000000);
                $table->decimal('base_quantity', 16, 3)->default(0.000);
                $table->string('status', 50)->default('ACTIVE')->index();
                $table->boolean('is_deleted')->default(false)->index();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_recipe_items');
        Schema::dropIfExists('service_recipes');

        if (Schema::hasTable('inventory_batches')) {
            Schema::table('inventory_batches', function (Blueprint $table) {
                $cols = ['variant_id', 'batch_number', 'cost_per_base_unit', 'initial_quantity', 'remaining_quantity', 'mfg_date', 'exp_date'];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('inventory_batches', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('invoice_items')) {
            Schema::table('invoice_items', function (Blueprint $table) {
                if (Schema::hasColumn('invoice_items', 'effective_base_unit_cost')) {
                    $table->dropColumn('effective_base_unit_cost');
                }
                if (Schema::hasColumn('invoice_items', 'variant_id')) {
                    $table->dropColumn('variant_id');
                }
            });
        }

        if (Schema::hasTable('purchase_bill_items')) {
            Schema::table('purchase_bill_items', function (Blueprint $table) {
                if (Schema::hasColumn('purchase_bill_items', 'variant_id')) {
                    $table->dropColumn('variant_id');
                }
            });
        }
    }
};
