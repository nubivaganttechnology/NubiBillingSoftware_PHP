<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\SyncController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CatalogueSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('product_categories', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('scope_type')->nullable();
            $table->string('business_id')->nullable();
            $table->string('business_type_id')->nullable();
            $table->string('category_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
        });
        DB::table('businesses')->insert([
            ['id' => 'BUS-1', 'business_id' => 'BUS-1', 'owner_uid' => 'OWNER-1', 'is_deleted' => 0],
            ['id' => 'BUS-2', 'business_id' => 'BUS-2', 'owner_uid' => 'OWNER-2', 'is_deleted' => 0],
        ]);
        Schema::create('product_subcategories', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('scope_type')->default('SYSTEM');
            $table->string('category_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });
    }

    public function test_full_catalogue_query_includes_active_inactive_and_deleted_rows(): void
    {
        $this->insertCategory('CAT-ACTIVE', 'ACTIVE', false, '2026-11-30 10:00:00');
        $this->insertCategory('CAT-INACTIVE', 'INACTIVE', false, '2026-11-30 10:01:00');
        $this->insertCategory('CAT-DELETED', 'INACTIVE', true, '2026-11-30 10:02:00');

        $response = $this->queryCatalogue();
        $this->assertSame(200, $response->getStatusCode());

        $documents = collect($response->getData(true))
            ->filter(fn (array $item): bool => isset($item['document']))
            ->mapWithKeys(fn (array $item): array => [
                basename($item['document']['name']) => $item['document']['fields'],
            ]);

        $this->assertSame(['CAT-ACTIVE', 'CAT-DELETED', 'CAT-INACTIVE'], $documents->keys()->sort()->values()->all());
        $this->assertSame('INACTIVE', $documents['CAT-INACTIVE']['status']['stringValue']);
        $this->assertFalse($documents['CAT-INACTIVE']['isActive']['booleanValue']);
        $this->assertFalse($documents['CAT-INACTIVE']['isDeleted']['booleanValue']);
        $this->assertTrue($documents['CAT-DELETED']['isDeleted']['booleanValue']);
        $this->assertArrayHasKey('deletedAt', $documents['CAT-DELETED']);
        $this->assertSame('CAT-ACTIVE', basename($response->getData(true)[0]['document']['name']));
        $this->assertArrayHasKey('readTime', $response->getData(true)[0]);
        $this->assertArrayHasKey('createTime', $response->getData(true)[0]['document']);
        $this->assertArrayHasKey('updateTime', $response->getData(true)[0]['document']);
        $this->assertSame($response->getData(true), $this->queryCatalogue()->getData(true));
    }

    public function test_catalogue_query_uses_relational_scope_and_parent_ids_over_stale_payload_values(): void
    {
        $this->insertCategory(
            'CAT-RELATIONAL',
            'ACTIVE',
            false,
            '2026-11-30 10:00:00',
            businessId: 'BUS-1',
            businessTypeId: 'BT-HARDWARE',
            payload: [
                'scopeType' => 'BUSINESS',
                'businessId' => 'BUS-OTHER',
                'businessTypeId' => 'BT-GROCERY',
                'categoryId' => 'PAYLOAD-CATEGORY',
            ],
        );
        DB::table('product_categories')->where('id', 'CAT-RELATIONAL')->update([
            'category_id' => 'CAT-DATABASE-PARENT',
        ]);

        $fields = $this->queryCatalogue()->getData(true)[0]['document']['fields'];

        $this->assertSame('SYSTEM', $fields['scopeType']['stringValue']);
        $this->assertSame('BUS-1', $fields['businessId']['stringValue']);
        $this->assertSame('BT-HARDWARE', $fields['businessTypeId']['stringValue']);
        $this->assertSame('CAT-DATABASE-PARENT', $fields['categoryId']['stringValue']);
    }

    public function test_catalogue_query_preserves_existing_wire_shape_for_incremental_filters(): void
    {
        $this->insertCategory('CAT-OLD', 'ACTIVE', false, '2026-11-30 09:00:00');
        $this->insertCategory('CAT-NEW', 'ACTIVE', false, '2026-11-30 10:00:00');

        $response = $this->queryCatalogue([
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'updatedAt'],
                    'op' => 'GREATER_THAN_OR_EQUAL',
                    'value' => ['timestampValue' => '2026-11-30T09:30:00+05:30'],
                ],
            ],
            'orderBy' => [
                ['field' => ['fieldPath' => 'updatedAt'], 'direction' => 'ASCENDING'],
                ['field' => ['fieldPath' => '__name__'], 'direction' => 'ASCENDING'],
            ],
        ]);
        $items = collect($response->getData(true))->filter(fn (array $item): bool => isset($item['document']));
        $this->assertCount(1, $items);
        $this->assertSame('CAT-NEW', basename($items->first()['document']['name']));
        $this->assertSame('2026-11-30T10:00:00+05:30', $items->first()['document']['fields']['updatedAt']['timestampValue']);
    }

    public function test_active_inactive_transitions_are_visible_to_incremental_queries(): void
    {
        $this->insertCategory('CAT-TRANSITION', 'ACTIVE', false, '2026-11-30 09:50:00');
        $active = $this->queryCatalogue($this->updatedSince('2026-11-30T09:49:00+05:30'))
            ->getData(true)[0]['document']['fields'];
        $this->assertSame('ACTIVE', $active['status']['stringValue']);

        DB::table('product_categories')->where('id', 'CAT-TRANSITION')->update([
            'status' => 'inactive',
            'updated_at' => '2026-11-30 10:00:00',
        ]);
        $inactive = $this->queryCatalogue($this->updatedSince('2026-11-30T09:59:00+05:30'))
            ->getData(true)[0]['document']['fields'];
        $this->assertSame('INACTIVE', $inactive['status']['stringValue']);
        $this->assertFalse($inactive['isActive']['booleanValue']);

        DB::table('product_categories')->where('id', 'CAT-TRANSITION')->update([
            'status' => 'active',
            'updated_at' => '2026-11-30 10:01:00',
        ]);
        $restored = $this->queryCatalogue($this->updatedSince('2026-11-30T10:00:00+05:30'))
            ->getData(true)[0]['document']['fields'];
        $this->assertSame('ACTIVE', $restored['status']['stringValue']);
        $this->assertTrue($restored['isActive']['booleanValue']);
    }

    public function test_subcategory_sync_uses_the_relational_parent_category_id(): void
    {
        DB::table('product_subcategories')->insert([
            'id' => 'SUB-1',
            'business_id' => null,
            'scope_type' => 'SYSTEM',
            'category_id' => 'CAT-RELATIONAL-PARENT',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-STALE-PAYLOAD']]),
            'created_at' => '2026-11-30 08:00:00',
            'updated_at' => '2026-11-30 10:00:00',
        ]);

        $query = Request::create('/sync/documents:runQuery', 'POST', [
            'structuredQuery' => [
                'from' => [['collectionId' => 'product_subcategories']],
                'limit' => 200,
            ],
            'readTime' => '2026-11-30T10:05:00+05:30',
        ]);
        $query->setUserResolver(fn () => $this->syncUser());
        $fields = app(SyncController::class)->runQuery($query)->getData(true)[0]['document']['fields'];

        $this->assertSame('CAT-RELATIONAL-PARENT', $fields['categoryId']['stringValue']);
    }

    public function test_business_id_filter_does_not_return_another_business_catalogue_row(): void
    {
        $this->insertCategory('CAT-BUS-1', 'ACTIVE', false, '2026-11-30 10:00:00', businessId: 'BUS-1');
        $this->insertCategory('CAT-BUS-2', 'ACTIVE', false, '2026-11-30 10:00:00', businessId: 'BUS-2');

        $items = collect($this->queryCatalogue([
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'businessId'],
                    'op' => 'EQUAL',
                    'value' => ['stringValue' => 'BUS-1'],
                ],
            ],
        ])->getData(true))->filter(fn (array $item): bool => isset($item['document']));

        $this->assertCount(1, $items);
        $this->assertSame('CAT-BUS-1', basename($items->first()['document']['name']));
    }

    public function test_utc_read_time_matches_app_timezone_updated_at_rows(): void
    {
        $this->insertCategory('CAT-IST', 'ACTIVE', false, '2026-11-30 12:55:59');

        $request = Request::create('/sync/documents:runQuery', 'POST', [
            'structuredQuery' => [
                'from' => [['collectionId' => 'product_categories']],
                'where' => [
                    'fieldFilter' => [
                        'field' => ['fieldPath' => 'scopeType'],
                        'op' => 'EQUAL',
                        'value' => ['stringValue' => 'SYSTEM'],
                    ],
                ],
                'orderBy' => [['field' => ['fieldPath' => '__name__'], 'direction' => 'ASCENDING']],
                'limit' => 200,
            ],
            'readTime' => '2026-11-30T09:30:00.000Z',
        ]);
        $request->setUserResolver(fn () => $this->syncUser());
        $docs = collect(app(SyncController::class)->runQuery($request)->getData(true))
            ->filter(fn (array $item): bool => isset($item['document']));

        $this->assertCount(1, $docs);
        $this->assertSame('CAT-IST', basename($docs->first()['document']['name']));
    }

    private function queryCatalogue(array $overrides = [])
    {
        $structuredQuery = array_merge([
            'from' => [['collectionId' => 'product_categories']],
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'scopeType'],
                    'op' => 'EQUAL',
                    'value' => ['stringValue' => 'SYSTEM'],
                ],
            ],
            'orderBy' => [['field' => ['fieldPath' => '__name__'], 'direction' => 'ASCENDING']],
            'limit' => 200,
        ], $overrides);

        $request = Request::create('/sync/documents:runQuery', 'POST', [
            'structuredQuery' => $structuredQuery,
            'readTime' => '2026-11-30T10:05:00+05:30',
        ]);
        $request->setUserResolver(fn () => $this->syncUser());

        return app(SyncController::class)->runQuery($request);
    }

    private function syncUser(): User
    {
        $user = new User;
        $user->forceFill([
            'id' => 'OWNER-1',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-1',
        ]);

        return $user;
    }

    private function updatedSince(string $timestamp): array
    {
        return [
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'updatedAt'],
                    'op' => 'GREATER_THAN_OR_EQUAL',
                    'value' => ['timestampValue' => $timestamp],
                ],
            ],
            'orderBy' => [
                ['field' => ['fieldPath' => 'updatedAt'], 'direction' => 'ASCENDING'],
                ['field' => ['fieldPath' => '__name__'], 'direction' => 'ASCENDING'],
            ],
        ];
    }

    private function insertCategory(
        string $id,
        string $status,
        bool $deleted,
        string $updatedAt,
        ?string $businessId = null,
        ?string $businessTypeId = null,
        array $payload = [],
    ): void {
        $fields = array_merge([
            'scopeType' => 'SYSTEM',
            'status' => $status,
            'isActive' => $status === 'ACTIVE',
            'isDeleted' => false,
            'updatedAt' => 'stale-payload-timestamp',
        ], $payload);

        DB::table('product_categories')->insert([
            'id' => $id,
            'scope_type' => 'SYSTEM',
            'business_id' => $businessId,
            'business_type_id' => $businessTypeId,
            'status' => strtolower($status),
            'is_deleted' => $deleted,
            'payload' => json_encode(['fields' => $fields]),
            'created_at' => '2026-11-30 08:00:00',
            'updated_at' => $updatedAt,
        ]);
    }
}
