<?php

use App\Models\ProductFieldDefinition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_field_definitions')) {
            Schema::table('product_field_definitions', function (Blueprint $table): void {
                if (! Schema::hasColumn('product_field_definitions', 'subcategory_id')) {
                    $table->string('subcategory_id', 100)->nullable()->after('category_id')->index();
                }
                if (! Schema::hasColumn('product_field_definitions', 'subcategory_scope_key')) {
                    $table->string('subcategory_scope_key', 100)
                        ->default(ProductFieldDefinition::CATEGORY_SCOPE_KEY)
                        ->after('subcategory_id')
                        ->index();
                }
            });

            DB::table('product_field_definitions')->update([
                'subcategory_scope_key' => DB::raw(
                    "COALESCE(NULLIF(TRIM(subcategory_id), ''), '".ProductFieldDefinition::CATEGORY_SCOPE_KEY."')"
                ),
            ]);

            Schema::table('product_field_definitions', function (Blueprint $table): void {
                if ($this->hasIndex('product_field_definitions', 'pfd_scope_entity_cat_key_unique')) {
                    $table->dropUnique('pfd_scope_entity_cat_key_unique');
                }
                if (! $this->hasIndex('product_field_definitions', 'pfd_scope_entity_cat_sub_key_unique')) {
                    $table->unique(
                        ['scope_key', 'entity_type', 'category_id', 'subcategory_scope_key', 'field_key'],
                        'pfd_scope_entity_cat_sub_key_unique'
                    );
                }
                if (! $this->hasIndex('product_field_definitions', 'pfd_entity_cat_sub_enabled_order_idx')) {
                    $table->index(
                        ['entity_type', 'category_id', 'subcategory_scope_key', 'is_enabled', 'display_order'],
                        'pfd_entity_cat_sub_enabled_order_idx'
                    );
                }
            });
        }

        if (Schema::hasTable('product_field_config_versions')) {
            Schema::table('product_field_config_versions', function (Blueprint $table): void {
                if (! Schema::hasColumn('product_field_config_versions', 'subcategory_id')) {
                    $table->string('subcategory_id', 100)->nullable()->after('category_id');
                }
                if (! Schema::hasColumn('product_field_config_versions', 'subcategory_scope_key')) {
                    $table->string('subcategory_scope_key', 100)
                        ->default(ProductFieldDefinition::CATEGORY_SCOPE_KEY)
                        ->after('subcategory_id');
                }
            });

            DB::table('product_field_config_versions')->update([
                'subcategory_scope_key' => DB::raw(
                    "COALESCE(NULLIF(TRIM(subcategory_id), ''), '".ProductFieldDefinition::CATEGORY_SCOPE_KEY."')"
                ),
            ]);

            Schema::table('product_field_config_versions', function (Blueprint $table): void {
                if ($this->hasIndex('product_field_config_versions', 'pfcv_scope_entity_cat_unique')) {
                    $table->dropUnique('pfcv_scope_entity_cat_unique');
                }
                if (! $this->hasIndex('product_field_config_versions', 'pfcv_scope_entity_cat_sub_unique')) {
                    $table->unique(
                        ['scope_key', 'entity_type', 'category_id', 'subcategory_scope_key'],
                        'pfcv_scope_entity_cat_sub_unique'
                    );
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('product_field_definitions')) {
            Schema::table('product_field_definitions', function (Blueprint $table): void {
                if ($this->hasIndex('product_field_definitions', 'pfd_scope_entity_cat_sub_key_unique')) {
                    $table->dropUnique('pfd_scope_entity_cat_sub_key_unique');
                }
                if ($this->hasIndex('product_field_definitions', 'pfd_entity_cat_sub_enabled_order_idx')) {
                    $table->dropIndex('pfd_entity_cat_sub_enabled_order_idx');
                }
                if ($this->hasIndex('product_field_definitions', 'product_field_definitions_subcategory_scope_key_index')) {
                    $table->dropIndex('product_field_definitions_subcategory_scope_key_index');
                }
                if ($this->hasIndex('product_field_definitions', 'product_field_definitions_subcategory_id_index')) {
                    $table->dropIndex('product_field_definitions_subcategory_id_index');
                }
                if (Schema::hasColumn('product_field_definitions', 'subcategory_scope_key')) {
                    $table->dropColumn('subcategory_scope_key');
                }
                if (Schema::hasColumn('product_field_definitions', 'subcategory_id')) {
                    $table->dropColumn('subcategory_id');
                }
            });

            Schema::table('product_field_definitions', function (Blueprint $table): void {
                if (! $this->hasIndex('product_field_definitions', 'pfd_scope_entity_cat_key_unique')) {
                    $table->unique(
                        ['scope_key', 'entity_type', 'category_id', 'field_key'],
                        'pfd_scope_entity_cat_key_unique'
                    );
                }
            });
        }

        if (Schema::hasTable('product_field_config_versions')) {
            Schema::table('product_field_config_versions', function (Blueprint $table): void {
                if ($this->hasIndex('product_field_config_versions', 'pfcv_scope_entity_cat_sub_unique')) {
                    $table->dropUnique('pfcv_scope_entity_cat_sub_unique');
                }
                if (Schema::hasColumn('product_field_config_versions', 'subcategory_scope_key')) {
                    $table->dropColumn('subcategory_scope_key');
                }
                if (Schema::hasColumn('product_field_config_versions', 'subcategory_id')) {
                    $table->dropColumn('subcategory_id');
                }
            });

            Schema::table('product_field_config_versions', function (Blueprint $table): void {
                if (! $this->hasIndex('product_field_config_versions', 'pfcv_scope_entity_cat_unique')) {
                    $table->unique(
                        ['scope_key', 'entity_type', 'category_id'],
                        'pfcv_scope_entity_cat_unique'
                    );
                }
            });
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? '') === $indexName) {
                    return true;
                }
            }

            return false;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $rows = DB::select(
                'SHOW INDEX FROM `'.$table.'` WHERE Key_name = ?',
                [$indexName]
            );

            return ! empty($rows);
        }

        return false;
    }
};
