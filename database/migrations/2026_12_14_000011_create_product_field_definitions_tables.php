<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_field_definitions')) {
            Schema::create('product_field_definitions', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('business_id', 100)->nullable()->index();
                $table->string('scope_key', 100)->index();
                $table->string('entity_type', 32)->default('PRODUCT')->index();
                $table->string('category_id', 100)->index();
                $table->string('field_key', 64);
                $table->string('field_label', 120);
                $table->string('field_type', 24);
                $table->boolean('is_required')->default(false);
                $table->boolean('is_enabled')->default(true)->index();
                $table->json('validation_rules')->nullable();
                $table->json('options')->nullable();
                $table->integer('display_order')->default(0);
                $table->unsignedInteger('definition_version')->default(1);
                $table->string('created_by', 100)->nullable();
                $table->string('updated_by', 100)->nullable();
                $table->timestamps();

                $table->unique(
                    ['scope_key', 'entity_type', 'category_id', 'field_key'],
                    'pfd_scope_entity_cat_key_unique'
                );
                $table->index(
                    ['entity_type', 'category_id', 'is_enabled', 'display_order'],
                    'pfd_entity_cat_enabled_order_idx'
                );
            });
        }

        if (! Schema::hasTable('product_field_config_versions')) {
            Schema::create('product_field_config_versions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('scope_key', 100);
                $table->string('entity_type', 32)->default('PRODUCT');
                $table->string('category_id', 100);
                $table->unsignedBigInteger('config_version')->default(1);
                $table->timestamps();

                $table->unique(
                    ['scope_key', 'entity_type', 'category_id'],
                    'pfcv_scope_entity_cat_unique'
                );
            });
        }

        // Seed the pilot Electronics category non-destructively if categories table exists.
        if (Schema::hasTable('product_categories')) {
            $now = now();
            DB::table('product_categories')->insertOrIgnore([
                'id' => 'SYS_CATEGORY_ELECTRONICS',
                'name' => 'Electronics',
                'slug' => 'electronics',
                'description' => 'Consumer and commercial electronics, appliances, and electrical hardware',
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (Schema::hasTable('business_type_category')
                && Schema::hasTable('business_types')
                && DB::table('business_types')->where('id', 'BT-ELECTRICAL')->exists()) {
                DB::table('business_type_category')->insertOrIgnore([
                    'business_type_id' => 'BT-ELECTRICAL',
                    'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_field_config_versions');
        Schema::dropIfExists('product_field_definitions');
    }
};
