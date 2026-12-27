<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('central_product_master_verified', function (Blueprint $table) {
            if (!Schema::hasColumn('central_product_master_verified', 'product_name')) {
                $table->string('product_name', 255)->nullable()->after('product_id')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'normalized_product_name')) {
                $table->string('normalized_product_name', 255)->nullable()->after('product_name')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'brand_id')) {
                $table->string('brand_id', 255)->nullable()->after('normalized_product_name')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'brand_name')) {
                $table->string('brand_name', 255)->nullable()->after('brand_id');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'category_id')) {
                $table->string('category_id', 255)->nullable()->after('brand_name')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'category_name')) {
                $table->string('category_name', 255)->nullable()->after('category_id');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'subcategory_id')) {
                $table->string('subcategory_id', 255)->nullable()->after('category_name')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'subcategory_name')) {
                $table->string('subcategory_name', 255)->nullable()->after('subcategory_id');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'business_type_id')) {
                $table->string('business_type_id', 255)->nullable()->after('subcategory_name')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'business_sub_type_id')) {
                $table->string('business_sub_type_id', 255)->nullable()->after('business_type_id')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'series_or_variant')) {
                $table->text('series_or_variant')->nullable()->after('business_sub_type_id');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'finish')) {
                $table->text('finish')->nullable()->after('series_or_variant');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'colour')) {
                $table->text('colour')->nullable()->after('finish');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'pack_sizes')) {
                $table->json('pack_sizes')->nullable()->after('colour');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'image_url')) {
                $table->text('image_url')->nullable()->after('pack_sizes');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'description')) {
                $table->text('description')->nullable()->after('image_url');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'coverage')) {
                $table->text('coverage')->nullable()->after('description');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'warranty')) {
                $table->text('warranty')->nullable()->after('coverage');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'drying_recoat_time')) {
                $table->text('drying_recoat_time')->nullable()->after('warranty');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'product_url')) {
                $table->text('product_url')->nullable()->after('drying_recoat_time');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'hsn_code')) {
                $table->string('hsn_code', 32)->nullable()->after('product_url')->index();
            }
            if (!Schema::hasColumn('central_product_master_verified', 'gst_rate')) {
                $table->decimal('gst_rate', 5, 2)->nullable()->after('hsn_code');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'base_unit_id')) {
                $table->string('base_unit_id', 64)->nullable()->after('gst_rate');
            }
            if (!Schema::hasColumn('central_product_master_verified', 'display_order')) {
                $table->integer('display_order')->default(0)->after('base_unit_id')->index();
            }
        });

        // Ensure text type for long fields
        Schema::table('central_product_master_verified', function (Blueprint $table) {
            $table->text('coverage')->nullable()->change();
            $table->text('warranty')->nullable()->change();
            $table->text('drying_recoat_time')->nullable()->change();
            $table->text('series_or_variant')->nullable()->change();
            $table->text('finish')->nullable()->change();
            $table->text('colour')->nullable()->change();
        });

        // Fast server-side backfill from existing payload JSON
        DB::statement("
            UPDATE central_product_master_verified
            SET
                product_name = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.productName.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.productName')), '')
                ),
                normalized_product_name = LOWER(COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.normalizedProductName.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.normalizedProductName')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.productName.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.productName')), '')
                )),
                brand_id = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.brandId.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.brandId')), '')
                ),
                brand_name = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.brandName.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.brandName')), '')
                ),
                category_id = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.categoryId.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.categoryId')), '')
                ),
                category_name = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.categoryName.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.categoryName')), '')
                ),
                subcategory_id = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.subcategoryId.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.subcategoryId')), '')
                ),
                subcategory_name = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.subcategoryName.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.subcategoryName')), '')
                ),
                business_type_id = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.businessTypeId.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.businessTypeId')), '')
                ),
                business_sub_type_id = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.businessSubTypeId.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.businessSubTypeId')), '')
                ),
                series_or_variant = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.seriesOrVariant.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.seriesOrVariant')), '')
                ),
                finish = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.finish.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.finish')), '')
                ),
                colour = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.colour.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.colour')), '')
                ),
                pack_sizes = JSON_EXTRACT(payload, '$.fields.packSizes'),
                image_url = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.imageUrl.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.imageUrl')), '')
                ),
                description = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.description.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.description')), '')
                ),
                coverage = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.coverage.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.coverage')), '')
                ),
                warranty = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.warranty.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.warranty')), '')
                ),
                drying_recoat_time = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.dryingRecoatTime.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.dryingRecoatTime')), '')
                ),
                product_url = COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.productUrl.stringValue')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.productUrl')), '')
                )
            WHERE payload IS NOT NULL
        ");
    }

    public function down(): void
    {
        Schema::table('central_product_master_verified', function (Blueprint $table) {
            $cols = [
                'product_name', 'normalized_product_name', 'brand_id', 'brand_name',
                'category_id', 'category_name', 'subcategory_id', 'subcategory_name',
                'business_type_id', 'business_sub_type_id', 'series_or_variant',
                'finish', 'colour', 'pack_sizes', 'image_url', 'description',
                'coverage', 'warranty', 'drying_recoat_time', 'product_url',
                'hsn_code', 'gst_rate', 'base_unit_id', 'display_order'
            ];
            foreach ($cols as $col) {
                if (Schema::hasColumn('central_product_master_verified', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
