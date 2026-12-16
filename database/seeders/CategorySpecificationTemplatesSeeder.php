<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CategorySpecificationTemplatesSeeder extends Seeder
{
    public function run(): void
    {
        $categories = DB::table('product_categories')->get();

        $templatesByKeyword = [
            'paint' => [
                ['key' => 'finish', 'label' => 'Finish', 'type' => 'SELECT', 'options' => ['Gloss', 'Semi-Gloss', 'High Gloss', 'Matte', 'Smooth Sheen', 'Eggshell', 'Satin', 'Textured', 'Standard'], 'is_variant_defining' => 1, 'is_required' => 0],
                ['key' => 'colour', 'label' => 'Colour / Shade', 'type' => 'TEXT', 'is_variant_defining' => 1, 'is_required' => 0],
                ['key' => 'coverage', 'label' => 'Theoretical Coverage', 'type' => 'TEXT', 'unit_dimension' => 'AREA', 'default_value' => '120 - 150 sq.ft/Ltr per coat'],
                ['key' => 'drying_time', 'label' => 'Drying & Recoat Time', 'type' => 'TEXT', 'default_value' => 'Surface dry: 30 mins; Recoat: 4 hrs'],
                ['key' => 'warranty', 'label' => 'Performance Warranty', 'type' => 'TEXT', 'default_value' => 'Standard Manufacturer Warranty'],
                ['key' => 'application_area', 'label' => 'Recommended Area', 'type' => 'SELECT', 'options' => ['Interior', 'Exterior', 'Both', 'Floor', 'Roof', 'Wood', 'Metal']],
            ],
            'steel' => [
                ['key' => 'grade', 'label' => 'Steel Grade', 'type' => 'SELECT', 'options' => ['Fe-500', 'Fe-500D', 'Fe-550', 'Fe-550D', 'Fe-600', 'MS Mild Steel'], 'is_variant_defining' => 1, 'is_required' => 1],
                ['key' => 'diameter', 'label' => 'Nominal Diameter (mm)', 'type' => 'SELECT', 'options' => ['8mm', '10mm', '12mm', '16mm', '20mm', '25mm', '28mm', '32mm'], 'is_variant_defining' => 1, 'is_required' => 1],
                ['key' => 'section_length', 'label' => 'Standard Length (m)', 'type' => 'NUMBER', 'unit_dimension' => 'LENGTH', 'default_value' => '12'],
                ['key' => 'weight_per_metre', 'label' => 'Nominal Weight (kg/m)', 'type' => 'NUMBER', 'unit_dimension' => 'WEIGHT'],
                ['key' => 'is_corrosion_resistant', 'label' => 'Corrosion Resistant (CRS)', 'type' => 'BOOLEAN'],
            ],
            'cement' => [
                ['key' => 'cement_grade', 'label' => 'Cement Grade / Type', 'type' => 'SELECT', 'options' => ['OPC 43 Grade', 'OPC 53 Grade', 'PPC (Portland Pozzolana)', 'PSC (Portland Slag)', 'White Cement'], 'is_variant_defining' => 1, 'is_required' => 1],
                ['key' => 'setting_time', 'label' => 'Initial Setting Time', 'type' => 'TEXT', 'default_value' => 'Min. 30 Minutes'],
                ['key' => 'compressive_strength', 'label' => '28-Day Strength (MPa)', 'type' => 'TEXT', 'default_value' => 'Min 53 MPa'],
                ['key' => 'packaging_type', 'label' => 'Packaging Bag Type', 'type' => 'SELECT', 'options' => ['HDPE Woven Bag', 'Paper Sack', 'Laminated Poly Bag']],
            ],
            'sand' => [
                ['key' => 'aggregate_size', 'label' => 'Aggregate Size', 'type' => 'SELECT', 'options' => ['10mm', '20mm', '40mm', 'M-Sand (Manufactured)', 'P-Sand (Plastering)', 'River Sand', 'Pit Sand'], 'is_variant_defining' => 1, 'is_required' => 1],
                ['key' => 'zone_classification', 'label' => 'Zone Classification', 'type' => 'SELECT', 'options' => ['Zone I (Coarse)', 'Zone II (Medium)', 'Zone III (Fine)', 'Zone IV']],
                ['key' => 'bulk_density', 'label' => 'Bulk Density (kg/cft)', 'type' => 'NUMBER', 'unit_dimension' => 'WEIGHT', 'default_value' => '48'],
            ],
            'brick' => [
                ['key' => 'brick_type', 'label' => 'Brick / Block Type', 'type' => 'SELECT', 'options' => ['Red Clay Wirecut', 'Fly Ash Brick', 'AAC Light Block', 'Concrete Hollow Block', 'Solid Block'], 'is_variant_defining' => 1, 'is_required' => 1],
                ['key' => 'dimensions', 'label' => 'Dimensions (L x W x H)', 'type' => 'TEXT', 'unit_dimension' => 'DIMENSION', 'default_value' => '9 x 4.25 x 2.75 inches'],
                ['key' => 'crushing_strength', 'label' => 'Crushing Strength (N/mm²)', 'type' => 'TEXT', 'default_value' => 'Min 7.5 N/mm²'],
            ],
            'hardware' => [
                ['key' => 'material_grade', 'label' => 'Material Grade', 'type' => 'SELECT', 'options' => ['Stainless Steel 304', 'Stainless Steel 202', 'Mild Steel (MS)', 'Brass', 'Aluminum', 'Zinc Alloy'], 'is_variant_defining' => 1],
                ['key' => 'thread_size', 'label' => 'Thread / Gauge Size', 'type' => 'TEXT', 'is_variant_defining' => 1],
                ['key' => 'length_mm', 'label' => 'Length (mm/inches)', 'type' => 'TEXT', 'unit_dimension' => 'LENGTH', 'is_variant_defining' => 1],
                ['key' => 'hardware_finish', 'label' => 'Surface Finish', 'type' => 'SELECT', 'options' => ['Zinc Plated', 'Black Oxide', 'Chrome Plated', 'Antique Brass', 'SS Satin', 'Nickel Plated']],
            ],
            'grocery' => [
                ['key' => 'dietary_type', 'label' => 'Dietary Classification', 'type' => 'SELECT', 'options' => ['Vegetarian (Green)', 'Non-Vegetarian (Red)', 'Egg', 'Vegan']],
                ['key' => 'shelf_life', 'label' => 'Shelf Life (Months)', 'type' => 'NUMBER', 'default_value' => '12'],
                ['key' => 'packaging', 'label' => 'Packaging Type', 'type' => 'SELECT', 'options' => ['Pouch', 'Bottle', 'Tetra Pack', 'Tin Can', 'Corrugated Box', 'Vacuum Bag']],
            ],
            'hotel' => [
                ['key' => 'facility_type', 'label' => 'Facility / Room Class', 'type' => 'SELECT', 'options' => ['Standard Room', 'Deluxe Room', 'Executive Suite', 'Banquet Hall', 'Conference Room', 'Restaurant Cover'], 'is_variant_defining' => 1, 'is_required' => 1],
                ['key' => 'max_occupancy', 'label' => 'Max Guest Occupancy', 'type' => 'NUMBER', 'default_value' => '2'],
                ['key' => 'meal_plan', 'label' => 'Default Meal Plan', 'type' => 'SELECT', 'options' => ['EP (Room Only)', 'CP (Bed & Breakfast)', 'MAP (Half Board)', 'AP (Full Board)']],
            ],
            'salon' => [
                ['key' => 'application_type', 'label' => 'Treatment / Service Type', 'type' => 'SELECT', 'options' => ['Hair Color', 'Hair Care & Spa', 'Facial & Skin', 'Manicure/Pedicure', 'Keratin / Smoothening', 'Styling'], 'is_variant_defining' => 1, 'is_required' => 1],
                ['key' => 'target_gender', 'label' => 'Target Gender', 'type' => 'SELECT', 'options' => ['Unisex', 'Female', 'Male', 'Kids']],
                ['key' => 'dosage_per_service', 'label' => 'Dispensed Unit per Service', 'type' => 'TEXT', 'default_value' => '30 - 60 mL per application'],
            ]
        ];

        $order = 0;
        foreach ($categories as $cat) {
            $catLower = strtolower($cat->name);
            $matchedKey = 'paint'; // default fallback for paint catalog
            
            foreach (array_keys($templatesByKeyword) as $kw) {
                if (str_contains($catLower, $kw)) {
                    $matchedKey = $kw;
                    break;
                }
            }

            $fields = $templatesByKeyword[$matchedKey];
            foreach ($fields as $f) {
                $order++;
                DB::table('category_specification_templates')->insertOrIgnore([
                    'id' => 'CST_' . Str::upper(Str::random(12)),
                    'category_id' => $cat->id,
                    'business_type_id' => $cat->business_type_id ?? null,
                    'field_key' => $f['key'],
                    'field_label' => $f['label'],
                    'field_type' => $f['type'],
                    'options' => isset($f['options']) ? json_encode($f['options']) : null,
                    'unit_dimension' => $f['unit_dimension'] ?? null,
                    'default_value' => $f['default_value'] ?? null,
                    'is_required' => $f['is_required'] ?? false,
                    'is_variant_defining' => $f['is_variant_defining'] ?? false,
                    'display_order' => $order,
                    'status' => 'ACTIVE',
                    'created_at' => now(),
                    'updated_at' => now()
                ]);
            }
        }
    }
}
