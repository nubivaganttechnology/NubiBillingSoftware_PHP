<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CentralProductVariantsBackfillSeeder extends Seeder
{
    public function run(): void
    {
        $products = DB::table('central_product_master_verified')->get();

        $variantInserts = [];
        $now = now();

        foreach ($products as $p) {
            $raw = $p->pack_sizes;
            $decoded = json_decode($raw, true);
            if (is_string($decoded)) {
                $raw = $decoded;
            }

            if (is_array($decoded)) {
                $packItems = $decoded;
            } elseif (is_string($raw) && !empty($raw) && $raw !== 'null') {
                $packItems = array_map('trim', explode(',', $raw));
            } else {
                $packItems = ['Standard Pack'];
            }

            $catName = strtolower($p->category_name ?? '');
            $prodName = strtolower($p->product_name ?? '');

            // 1. Determine Product Primary Base Unit
            $primaryBaseUnit = 'SYS_UNIT_LITRE'; // Default for paints
            if (str_contains($catName, 'wall covering') || str_contains($catName, 'wallpaper')) {
                $primaryBaseUnit = 'SYS_UNIT_ROLL';
            } elseif (str_contains($catName, 'tool') || str_contains($catName, 'brush') || str_contains($catName, 'accessory')) {
                $primaryBaseUnit = 'SYS_UNIT_PIECE';
            } elseif (str_contains($catName, 'putty') || str_contains($catName, 'powder') || str_contains($catName, 'adhesive')) {
                $primaryBaseUnit = 'SYS_UNIT_KG';
            } elseif (str_contains($catName, 'diy') && str_contains($prodName, 'kit')) {
                $primaryBaseUnit = 'SYS_UNIT_SET';
            }

            $variantsForJson = [];
            $first = true;
            $order = 0;

            foreach ($packItems as $item) {
                $item = trim($item, " \t\n\r\0\x0B\"'");
                if (empty($item)) continue;

                $order++;
                $variantBaseUnit = $primaryBaseUnit;
                $factor = 1.000000;

                // Parse quantity and unit from item string
                if (preg_match('/([0-9\.\/]+)\s*([a-zA-Z\s]+)/', $item, $matches)) {
                    $qtyVal = (float)$matches[1];
                    $unitStr = strtolower(trim($matches[2]));

                    if (str_contains($unitStr, 'kg')) {
                        $variantBaseUnit = 'SYS_UNIT_KG';
                        $factor = $qtyVal > 0 ? $qtyVal : 1.0;
                    } elseif (str_contains($unitStr, 'g') && !str_contains($unitStr, 'kg')) {
                        $variantBaseUnit = 'SYS_UNIT_KG';
                        $factor = $qtyVal > 0 ? ($qtyVal / 1000.0) : 0.001;
                    } elseif (str_contains($unitStr, 'ml')) {
                        $variantBaseUnit = 'SYS_UNIT_LITRE';
                        $factor = $qtyVal > 0 ? ($qtyVal / 1000.0) : 0.001;
                    } elseif (str_contains($unitStr, 'l')) {
                        $variantBaseUnit = 'SYS_UNIT_LITRE';
                        $factor = $qtyVal > 0 ? $qtyVal : 1.0;
                    } elseif (str_contains($unitStr, 'cft')) {
                        $variantBaseUnit = 'SYS_UNIT_CFT';
                        $factor = $qtyVal > 0 ? $qtyVal : 1.0;
                    }
                } elseif (preg_match('/^[0-9\.]+$/', $item)) {
                    // Plain numeric e.g. "4", "20"
                    $factor = (float)$item;
                }

                if ($first) {
                    $primaryBaseUnit = $variantBaseUnit;
                }

                $variantId = 'VAR_' . substr(md5($p->id . '_' . $item . '_' . $order), 0, 16);
                $variantName = $item === 'Standard Pack' ? $p->product_name : ($p->product_name . ' • ' . $item);

                $attrs = [
                    'finish' => $p->finish ?? null,
                    'colour' => $p->colour ?? null,
                    'packSize' => $item
                ];

                $variantRecord = [
                    'id' => $variantId,
                    'central_product_id' => $p->id,
                    'variant_name' => $variantName,
                    'sku' => $p->id . '-' . Str::slug($item),
                    'barcode' => null,
                    'pack_size' => $item,
                    'base_unit_id' => $variantBaseUnit,
                    'purchase_unit_id' => $variantBaseUnit,
                    'purchase_conversion_factor' => $factor,
                    'default_sales_unit_id' => $variantBaseUnit,
                    'sales_conversion_factor' => $factor,
                    'attribute_values' => json_encode($attrs),
                    'mrp_paise' => null,
                    'selling_price_paise' => null,
                    'purchase_rate_paise' => null,
                    'hsn_code' => $p->hsn_code ?? null,
                    'gst_rate' => $p->gst_rate ?? null,
                    'is_default' => $first ? 1 : 0,
                    'display_order' => $order,
                    'status' => 'ACTIVE',
                    'created_at' => $now,
                    'updated_at' => $now
                ];

                $variantInserts[] = $variantRecord;

                $variantsForJson[] = [
                    'variantId' => $variantId,
                    'variantName' => $variantName,
                    'packSize' => $item,
                    'baseUnitId' => $variantBaseUnit,
                    'conversionFactor' => $factor,
                    'isDefault' => $first,
                    'attributes' => $attrs
                ];

                $first = false;
            }

            // Update parent central_product_master_verified with base_unit_id & dual-write to payload
            $payload = json_decode($p->payload, true) ?: ['fields' => []];
            $payload['fields']['baseUnitId'] = $primaryBaseUnit;
            $payload['fields']['variants'] = $variantsForJson;

            DB::table('central_product_master_verified')
                ->where('id', $p->id)
                ->update([
                    'base_unit_id' => $primaryBaseUnit,
                    'payload' => json_encode($payload),
                    'updated_at' => $now
                ]);
        }

        // Insert variants in chunks
        foreach (array_chunk($variantInserts, 500) as $chunk) {
            DB::table('central_product_variants')->insertOrIgnore($chunk);
        }

        echo "Successfully backfilled " . count($variantInserts) . " central product variants across " . count($products) . " products.\n";
    }
}
