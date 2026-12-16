<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Additive columns for existing business_types table
        if (Schema::hasTable('business_types')) {
            Schema::table('business_types', function (Blueprint $table) {
                if (! Schema::hasColumn('business_types', 'name')) {
                    $table->string('name', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('business_types', 'slug')) {
                    $table->string('slug', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('business_types', 'description')) {
                    $table->text('description')->nullable();
                }
                if (! Schema::hasColumn('business_types', 'icon_url')) {
                    $table->string('icon_url', 500)->nullable();
                }
                if (! Schema::hasColumn('business_types', 'display_order')) {
                    $table->integer('display_order')->default(0)->index();
                }
            });
        }

        // 2. Additive columns for existing business_sub_types table (used as outlet_types)
        if (Schema::hasTable('business_sub_types')) {
            Schema::table('business_sub_types', function (Blueprint $table) {
                if (! Schema::hasColumn('business_sub_types', 'name')) {
                    $table->string('name', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('business_sub_types', 'slug')) {
                    $table->string('slug', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('business_sub_types', 'description')) {
                    $table->text('description')->nullable();
                }
                if (! Schema::hasColumn('business_sub_types', 'display_order')) {
                    $table->integer('display_order')->default(0)->index();
                }
            });
        }

        // 3. Additive columns for existing product_categories table
        if (Schema::hasTable('product_categories')) {
            Schema::table('product_categories', function (Blueprint $table) {
                if (! Schema::hasColumn('product_categories', 'name')) {
                    $table->string('name', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('product_categories', 'slug')) {
                    $table->string('slug', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('product_categories', 'description')) {
                    $table->text('description')->nullable();
                }
                if (! Schema::hasColumn('product_categories', 'icon_url')) {
                    $table->string('icon_url', 500)->nullable();
                }
                if (! Schema::hasColumn('product_categories', 'display_order')) {
                    $table->integer('display_order')->default(0)->index();
                }
            });
        }

        // 4. Additive columns for existing product_subcategories table
        if (Schema::hasTable('product_subcategories')) {
            Schema::table('product_subcategories', function (Blueprint $table) {
                if (! Schema::hasColumn('product_subcategories', 'category_id')) {
                    $table->string('category_id', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('product_subcategories', 'name')) {
                    $table->string('name', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('product_subcategories', 'slug')) {
                    $table->string('slug', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('product_subcategories', 'description')) {
                    $table->text('description')->nullable();
                }
                if (! Schema::hasColumn('product_subcategories', 'display_order')) {
                    $table->integer('display_order')->default(0)->index();
                }
            });
        }

        // 5. Additive columns for existing brands table
        if (Schema::hasTable('brands')) {
            Schema::table('brands', function (Blueprint $table) {
                if (! Schema::hasColumn('brands', 'name')) {
                    $table->string('name', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('brands', 'slug')) {
                    $table->string('slug', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('brands', 'description')) {
                    $table->text('description')->nullable();
                }
                if (! Schema::hasColumn('brands', 'logo_url')) {
                    $table->string('logo_url', 500)->nullable();
                }
                if (! Schema::hasColumn('brands', 'display_order')) {
                    $table->integer('display_order')->default(0)->index();
                }
            });
        }

        // 6. Additive columns for existing audit_logs table
        if (Schema::hasTable('audit_logs')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                if (! Schema::hasColumn('audit_logs', 'super_admin_id')) {
                    $table->string('super_admin_id', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('audit_logs', 'module')) {
                    $table->string('module', 100)->nullable()->index();
                }
                if (! Schema::hasColumn('audit_logs', 'record_id')) {
                    $table->string('record_id', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('audit_logs', 'action')) {
                    $table->string('action', 50)->nullable()->index();
                }
                if (! Schema::hasColumn('audit_logs', 'previous_values')) {
                    $table->json('previous_values')->nullable();
                }
                if (! Schema::hasColumn('audit_logs', 'updated_values')) {
                    $table->json('updated_values')->nullable();
                }
            });
        }

        // 7. Pivot: business_type_outlet_type (many-to-many)
        if (! Schema::hasTable('business_type_outlet_type')) {
            Schema::create('business_type_outlet_type', function (Blueprint $table) {
                $table->id();
                $table->string('business_type_id', 255)->index();
                $table->string('outlet_type_id', 255)->index();
                $table->timestamps();
                $table->unique(['business_type_id', 'outlet_type_id'], 'bt_ot_unique');
            });
        }

        // 8. Pivot: business_type_category (many-to-many)
        if (! Schema::hasTable('business_type_category')) {
            Schema::create('business_type_category', function (Blueprint $table) {
                $table->id();
                $table->string('business_type_id', 255)->index();
                $table->string('category_id', 255)->index();
                $table->timestamps();
                $table->unique(['business_type_id', 'category_id'], 'bt_cat_unique');
            });
        }

        // 9. Pivot: brand_category (many-to-many)
        if (! Schema::hasTable('brand_category')) {
            Schema::create('brand_category', function (Blueprint $table) {
                $table->id();
                $table->string('brand_id', 255)->index();
                $table->string('category_id', 255)->index();
                $table->timestamps();
                $table->unique(['brand_id', 'category_id'], 'brand_cat_unique');
            });
        }

        // 10. Pivot: brand_business_type (many-to-many)
        if (! Schema::hasTable('brand_business_type')) {
            Schema::create('brand_business_type', function (Blueprint $table) {
                $table->id();
                $table->string('brand_id', 255)->index();
                $table->string('business_type_id', 255)->index();
                $table->timestamps();
                $table->unique(['brand_id', 'business_type_id'], 'brand_bt_unique');
            });
        }

        // 11. Safe Data Backfilling for existing records
        $this->backfillExistingMasterData();
    }

    /**
     * Backfill columns and pivot tables from existing document payloads.
     */
    private function backfillExistingMasterData(): void
    {
        $now = now();

        // Business Types backfill
        if (Schema::hasTable('business_types')) {
            $businessTypes = DB::table('business_types')->get();
            foreach ($businessTypes as $bt) {
                $payload = json_decode($bt->payload ?? '{}', true);
                $fields = $payload['fields'] ?? [];
                $name = $fields['name'] ?? $bt->id;
                $slug = Str::slug($name);
                $description = $fields['description'] ?? null;
                $icon = $fields['icon'] ?? $fields['iconUrl'] ?? null;
                $order = $fields['displayOrder'] ?? 0;

                DB::table('business_types')->where('id', $bt->id)->update([
                    'name' => $bt->name ?: $name,
                    'slug' => $bt->slug ?: $slug,
                    'description' => $bt->description ?: $description,
                    'icon_url' => $bt->icon_url ?: $icon,
                    'display_order' => $bt->display_order ?: (int) $order,
                ]);
            }
        }

        // Business Sub Types (Outlet Types) backfill & pivot sync
        if (Schema::hasTable('business_sub_types')) {
            $subTypes = DB::table('business_sub_types')->get();
            foreach ($subTypes as $st) {
                $payload = json_decode($st->payload ?? '{}', true);
                $fields = $payload['fields'] ?? [];
                $name = $fields['name'] ?? $st->id;
                $slug = Str::slug($name);
                $description = $fields['description'] ?? null;
                $order = $fields['displayOrder'] ?? 0;
                $btId = $fields['businessTypeId'] ?? null;

                DB::table('business_sub_types')->where('id', $st->id)->update([
                    'name' => $st->name ?: $name,
                    'slug' => $st->slug ?: $slug,
                    'description' => $st->description ?: $description,
                    'display_order' => $st->display_order ?: (int) $order,
                ]);

                if ($btId) {
                    DB::table('business_type_outlet_type')->updateOrInsert(
                        ['business_type_id' => $btId, 'outlet_type_id' => $st->id],
                        ['created_at' => $now, 'updated_at' => $now]
                    );
                }
            }
        }

        // Product Categories backfill & business type category pivot sync
        if (Schema::hasTable('product_categories')) {
            $cats = DB::table('product_categories')->get();
            foreach ($cats as $cat) {
                $payload = json_decode($cat->payload ?? '{}', true);
                $fields = $payload['fields'] ?? [];
                $name = $fields['name'] ?? $fields['categoryName'] ?? $cat->id;
                $slug = Str::slug($name);
                $description = $fields['description'] ?? null;
                $icon = $fields['icon'] ?? $fields['imageUrl'] ?? null;
                $order = $fields['displayOrder'] ?? $fields['sortOrder'] ?? 0;
                $rawBt = $fields['businessTypeId'] ?? null;

                DB::table('product_categories')->where('id', $cat->id)->update([
                    'name' => $cat->name ?: $name,
                    'slug' => $cat->slug ?: $slug,
                    'description' => $cat->description ?: $description,
                    'icon_url' => $cat->icon_url ?: $icon,
                    'display_order' => $cat->display_order ?: (int) $order,
                ]);

                if ($rawBt) {
                    $btId = str_starts_with($rawBt, 'BT-') ? $rawBt : 'BT-' . strtoupper($rawBt);
                    DB::table('business_type_category')->updateOrInsert(
                        ['business_type_id' => $btId, 'category_id' => $cat->id],
                        ['created_at' => $now, 'updated_at' => $now]
                    );
                }
            }
        }

        // Product Subcategories backfill
        if (Schema::hasTable('product_subcategories')) {
            $subs = DB::table('product_subcategories')->get();
            foreach ($subs as $sub) {
                $payload = json_decode($sub->payload ?? '{}', true);
                $fields = $payload['fields'] ?? [];
                $name = $fields['name'] ?? $fields['subcategoryName'] ?? $sub->id;
                $slug = Str::slug($name);
                $catId = $fields['categoryId'] ?? null;
                $description = $fields['description'] ?? null;
                $order = $fields['displayOrder'] ?? $fields['sortOrder'] ?? 0;

                DB::table('product_subcategories')->where('id', $sub->id)->update([
                    'category_id' => $sub->category_id ?: $catId,
                    'name' => $sub->name ?: $name,
                    'slug' => $sub->slug ?: $slug,
                    'description' => $sub->description ?: $description,
                    'display_order' => $sub->display_order ?: (int) $order,
                ]);
            }
        }

        // Brands backfill & pivots
        if (Schema::hasTable('brands')) {
            $brands = DB::table('brands')->get();
            foreach ($brands as $brand) {
                $payload = json_decode($brand->payload ?? '{}', true);
                $fields = $payload['fields'] ?? [];
                $name = $fields['name'] ?? $fields['brandName'] ?? $brand->id;
                $slug = Str::slug($name);
                $description = $fields['description'] ?? null;
                $logo = $fields['logo'] ?? $fields['logoUrl'] ?? null;
                $order = $fields['displayOrder'] ?? 0;
                $rawBt = $fields['businessTypeId'] ?? null;

                DB::table('brands')->where('id', $brand->id)->update([
                    'name' => $brand->name ?: $name,
                    'slug' => $brand->slug ?: $slug,
                    'description' => $brand->description ?: $description,
                    'logo_url' => $brand->logo_url ?: $logo,
                    'display_order' => $brand->display_order ?: (int) $order,
                ]);

                if ($rawBt) {
                    $btId = str_starts_with($rawBt, 'BT-') ? $rawBt : 'BT-' . strtoupper($rawBt);
                    DB::table('brand_business_type')->updateOrInsert(
                        ['brand_id' => $brand->id, 'business_type_id' => $btId],
                        ['created_at' => $now, 'updated_at' => $now]
                    );
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('brand_business_type');
        Schema::dropIfExists('brand_category');
        Schema::dropIfExists('business_type_category');
        Schema::dropIfExists('business_type_outlet_type');
    }
};
