<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Clean up & populate any blank fields in canonical 31 system units
        $unitUpdates = [
            'SYS_UNIT_BUCKET' => ['name' => 'Bucket', 'display_name' => 'Bucket', 'symbol' => 'Bkt', 'code' => 'bkt', 'measurement_dimension' => 'COUNT', 'allow_fractional' => 0, 'decimal_precision' => 0],
            'SYS_UNIT_CAN' => ['name' => 'Can', 'display_name' => 'Can', 'symbol' => 'Can', 'code' => 'can', 'measurement_dimension' => 'COUNT', 'allow_fractional' => 0, 'decimal_precision' => 0],
            'SYS_UNIT_KILOGRAM' => ['name' => 'Kilogram', 'display_name' => 'Kilogram (Kg)', 'symbol' => 'KG', 'code' => 'kg_alt', 'measurement_dimension' => 'WEIGHT', 'allow_fractional' => 1, 'decimal_precision' => 3],
            'SYS_UNIT_MILLILITRE' => ['name' => 'Millilitre', 'display_name' => 'Millilitre (mL)', 'symbol' => 'mL', 'code' => 'ml_alt', 'measurement_dimension' => 'VOLUME', 'allow_fractional' => 1, 'decimal_precision' => 2],
            'SYS_UNIT_PACK' => ['name' => 'Pack', 'display_name' => 'Pack', 'symbol' => 'Pack', 'code' => 'pack', 'measurement_dimension' => 'COUNT', 'allow_fractional' => 0, 'decimal_precision' => 0],
            'SYS_UNIT_SHEET' => ['name' => 'Sheet', 'display_name' => 'Sheet', 'symbol' => 'Sheet', 'code' => 'sheet', 'measurement_dimension' => 'COUNT', 'allow_fractional' => 0, 'decimal_precision' => 0],
            'SYS_UNIT_SQUARE_FOOT' => ['name' => 'Square Foot', 'display_name' => 'Square Foot (SqFt)', 'symbol' => 'SqFt', 'code' => 'sqft_alt', 'measurement_dimension' => 'AREA', 'allow_fractional' => 1, 'decimal_precision' => 2],
            'SYS_UNIT_SQUARE_METRE' => ['name' => 'Square Metre', 'display_name' => 'Square Metre (SqM)', 'symbol' => 'SqM', 'code' => 'sqm', 'measurement_dimension' => 'AREA', 'allow_fractional' => 1, 'decimal_precision' => 2],
        ];

        foreach ($unitUpdates as $unitId => $data) {
            DB::table('units')->where('id', $unitId)->update($data);
        }

        // 2. Create unit_conversions table
        if (!Schema::hasTable('unit_conversions')) {
            Schema::create('unit_conversions', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('from_unit_id', 64);
                $table->string('to_unit_id', 64);
                $table->enum('operator', ['MULTIPLY', 'DIVIDE'])->default('MULTIPLY');
                $table->decimal('conversion_factor', 16, 6)->default(1.000000);
                $table->string('product_id', 64)->nullable()->comment('Product-specific conversion if set');
                $table->string('business_type_id', 64)->nullable()->comment('Industry default if set');
                $table->string('description', 255)->nullable();
                $table->enum('status', ['ACTIVE', 'INACTIVE'])->default('ACTIVE');
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['from_unit_id', 'to_unit_id'], 'idx_uc_from_to');
                $table->index('product_id', 'idx_uc_product');
                $table->index('business_type_id', 'idx_uc_business_type');
            });

            // Seed standard universal unit conversions
            $standardConversions = [
                ['id' => 'UC_MT_TO_KG', 'from_unit_id' => 'SYS_UNIT_METRIC_TON', 'to_unit_id' => 'SYS_UNIT_KG', 'operator' => 'MULTIPLY', 'conversion_factor' => 1000.000000, 'description' => '1 Metric Tonne = 1000 Kilograms'],
                ['id' => 'UC_KG_TO_GRAM', 'from_unit_id' => 'SYS_UNIT_KG', 'to_unit_id' => 'SYS_UNIT_GRAM', 'operator' => 'MULTIPLY', 'conversion_factor' => 1000.000000, 'description' => '1 Kilogram = 1000 Grams'],
                ['id' => 'UC_LITRE_TO_ML', 'from_unit_id' => 'SYS_UNIT_LITRE', 'to_unit_id' => 'SYS_UNIT_ML', 'operator' => 'MULTIPLY', 'conversion_factor' => 1000.000000, 'description' => '1 Litre = 1000 Millilitres'],
                ['id' => 'UC_BRASS_TO_CFT', 'from_unit_id' => 'SYS_UNIT_BRASS', 'to_unit_id' => 'SYS_UNIT_CFT', 'operator' => 'MULTIPLY', 'conversion_factor' => 100.000000, 'description' => '1 Brass = 100 Cubic Feet (Sand/Gravel)'],
                ['id' => 'UC_METRE_TO_CM', 'from_unit_id' => 'SYS_UNIT_METRE', 'to_unit_id' => 'SYS_UNIT_CM', 'operator' => 'MULTIPLY', 'conversion_factor' => 100.000000, 'description' => '1 Metre = 100 Centimetres'],
                ['id' => 'UC_DOZEN_TO_PCS', 'from_unit_id' => 'SYS_UNIT_DOZEN', 'to_unit_id' => 'SYS_UNIT_PIECE', 'operator' => 'MULTIPLY', 'conversion_factor' => 12.000000, 'description' => '1 Dozen = 12 Pieces'],
                ['id' => 'UC_1000NOS_TO_PCS', 'from_unit_id' => 'SYS_UNIT_THOUSAND_NOS', 'to_unit_id' => 'SYS_UNIT_PIECE', 'operator' => 'MULTIPLY', 'conversion_factor' => 1000.000000, 'description' => '1 Thousand Nos = 1000 Pieces (Bricks)'],
                ['id' => 'UC_MT_TO_BAG_50KG', 'from_unit_id' => 'SYS_UNIT_METRIC_TON', 'to_unit_id' => 'SYS_UNIT_BAG', 'operator' => 'MULTIPLY', 'conversion_factor' => 20.000000, 'description' => '1 Metric Tonne = 20 Bags of 50 Kg Cement'],
            ];

            foreach ($standardConversions as $sc) {
                $sc['created_at'] = now();
                $sc['updated_at'] = now();
                DB::table('unit_conversions')->insertOrIgnore($sc);
            }
        }

        // 3. Create category_specification_templates table
        if (!Schema::hasTable('category_specification_templates')) {
            Schema::create('category_specification_templates', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('category_id', 64);
                $table->string('business_type_id', 64)->nullable();
                $table->string('field_key', 64);
                $table->string('field_label', 128);
                $table->enum('field_type', ['TEXT', 'NUMBER', 'SELECT', 'MULTISELECT', 'DIMENSION', 'BOOLEAN'])->default('TEXT');
                $table->json('options')->nullable();
                $table->string('unit_dimension', 32)->nullable();
                $table->string('default_value', 255)->nullable();
                $table->boolean('is_required')->default(false);
                $table->boolean('is_variant_defining')->default(false);
                $table->integer('display_order')->default(0);
                $table->enum('status', ['ACTIVE', 'INACTIVE'])->default('ACTIVE');
                $table->timestamps();

                $table->index('category_id', 'idx_cst_category');
                $table->index('business_type_id', 'idx_cst_business_type');
                $table->unique(['category_id', 'field_key'], 'uniq_cat_field_key');
            });
        }

        // 4. Create central_product_variants table
        if (!Schema::hasTable('central_product_variants')) {
            Schema::create('central_product_variants', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('central_product_id', 64);
                $table->string('variant_name', 255);
                $table->string('sku', 128)->nullable();
                $table->string('barcode', 64)->nullable();
                $table->string('pack_size', 64)->nullable();
                $table->string('base_unit_id', 64)->default('SYS_UNIT_PIECE');
                $table->string('purchase_unit_id', 64)->nullable();
                $table->decimal('purchase_conversion_factor', 16, 6)->default(1.000000);
                $table->string('default_sales_unit_id', 64)->nullable();
                $table->decimal('sales_conversion_factor', 16, 6)->default(1.000000);
                $table->json('attribute_values')->nullable();
                $table->unsignedBigInteger('mrp_paise')->nullable();
                $table->unsignedBigInteger('selling_price_paise')->nullable();
                $table->unsignedBigInteger('purchase_rate_paise')->nullable();
                $table->string('hsn_code', 32)->nullable();
                $table->decimal('gst_rate', 5, 2)->nullable();
                $table->boolean('is_default')->default(false);
                $table->integer('display_order')->default(0);
                $table->enum('status', ['ACTIVE', 'INACTIVE', 'ARCHIVED'])->default('ACTIVE');
                $table->timestamps();

                $table->index('central_product_id', 'idx_cpv_product');
                $table->index('barcode', 'idx_cpv_barcode');
                $table->index('sku', 'idx_cpv_sku');
                $table->index('base_unit_id', 'idx_cpv_base_unit');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('central_product_variants');
        Schema::dropIfExists('category_specification_templates');
        Schema::dropIfExists('unit_conversions');
    }
};
