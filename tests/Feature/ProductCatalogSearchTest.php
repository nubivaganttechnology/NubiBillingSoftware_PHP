<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Tests\Support\CreatesActiveSubscription;

class ProductCatalogSearchTest extends TestCase
{
    use RefreshDatabase;
    use CreatesActiveSubscription;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'usr_catalog_search_1',
            'name' => 'Catalog Search Owner',
            'email' => 'catalog-search@example.test',
            'phone' => '9876540001',
            'password' => Hash::make('Secret123!'),
            'role' => 'ADMIN',
            'status' => 'ACTIVE',
            'business_id' => 'business-search-test',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $this->owner->save();

        DB::table('businesses')->insert([
            'id' => 'business-search-test',
            'document_path' => 'businesses/business-search-test',
            'business_id' => 'business-search-test',
            'name' => 'Catalog Search Business',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'businessId' => 'business-search-test',
                'ownerUid' => $this->owner->id,
                'businessName' => 'Catalog Search Business',
            ]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createActiveSubscription(
            'business-search-test',
            (string) $this->owner->id,
        );
    }

    public function test_search_returns_global_catalog_rows_by_scalar_columns_and_master_id(): void
    {
        $this->insertProduct([
            'id' => 41001,
            'master_product_id' => 'catalog-item-41001',
            'product_name' => 'Catalog Search Widget',
            'brand_name' => 'Northwind Brand',
            'category_name' => 'Workshop Supplies',
        ]);

        foreach (['Catalog Search Widget', 'Northwind Brand', 'Workshop Supplies', 'catalog-item-41001'] as $search) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/products?business_id=business-search-test&search='.urlencode($search))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.masterProductId', 'catalog-item-41001')
                ->assertJsonPath('data.0.name', 'Catalog Search Widget')
                ->assertJsonPath('data.0.brand', 'Northwind Brand')
                ->assertJsonPath('data.0.category', 'Workshop Supplies');
        }
    }

    public function test_search_keeps_legacy_payload_products_and_business_scope(): void
    {
        $this->insertProduct([
            'id' => 41002,
            'business_id' => 'business-search-test',
            'payload' => json_encode(['fields' => [
                'productId' => 'legacy-widget',
                'productName' => 'Legacy Search Widget',
                'brand' => 'Legacy Brand',
            ]]),
        ]);
        $this->insertProduct([
            'id' => 41003,
            'business_id' => 'different-business',
            'payload' => json_encode(['fields' => [
                'productId' => 'private-widget',
                'productName' => 'Legacy Search Widget Private',
            ]]),
        ]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?business_id=business-search-test&search=Legacy%20Search%20Widget')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.productId', 'legacy-widget');
    }

    /** @param array<string, mixed> $attributes */
    private function insertProduct(array $attributes): void
    {
        DB::table('products')->insert(array_merge([
            'document_path' => null,
            'business_id' => null,
            'outlet_id' => null,
            'tenant_id' => null,
            'product_id' => null,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }
}
