<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\SyncController;
use App\Models\User;
use App\Services\EmployeePermissionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SyncAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
        Schema::create('users', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('role')->default('OWNER');
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        DB::table('users')->insert([
            ['id' => 'OWNER-1', 'business_id' => 'BUS-1', 'role' => 'OWNER', 'status' => 'ACTIVE', 'is_deleted' => 0],
            ['id' => 'OWNER-2', 'business_id' => 'BUS-2', 'role' => 'OWNER', 'status' => 'ACTIVE', 'is_deleted' => 0],
        ]);

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
        });
        DB::table('outlets')->insert([
            ['id' => 'OUT-1', 'business_id' => 'BUS-1', 'outlet_id' => 'OUT-1', 'is_deleted' => 0],
            ['id' => 'OUT-2', 'business_id' => 'BUS-2', 'outlet_id' => 'OUT-2', 'is_deleted' => 0],
        ]);

        Schema::create('product_categories', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('scope_type')->default('SYSTEM');
            $table->string('category_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function test_sync_endpoints_reject_unauthenticated_requests(): void
    {
        $this->postJson('/api/v1/sync/delta', ['business_id' => 'BUS-1'])->assertUnauthorized();
        $this->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => ['from' => [['collectionId' => 'product_categories']]],
        ])->assertUnauthorized();
    }

    public function test_authorized_business_can_read_and_sync_its_business_records(): void
    {
        $this->insertCategory('CAT-1', 'BUS-1', 'BUSINESS', 'ACTIVE', false);

        $this->asOwner()->postJson('/api/v1/sync/delta', ['business_id' => 'BUS-1'])
            ->assertOk();
        $response = $this->asOwner()->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => $this->syncQuery('businessId', 'BUS-1'),
        ])->assertOk();

        $this->assertSame('CAT-1', basename($response->json('0.document.name')));
    }

    public function test_business_query_filter_cannot_request_another_business(): void
    {
        $this->insertCategory('CAT-OTHER', 'BUS-2', 'BUSINESS', 'ACTIVE', false);

        $this->asOwner()->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => $this->syncQuery('businessId', 'BUS-2'),
        ])->assertForbidden();
    }

    public function test_system_catalogue_remains_available_without_returning_other_business_rows(): void
    {
        $this->insertCategory('CAT-SYSTEM', null, 'SYSTEM', 'ACTIVE', false);
        $this->insertCategory('CAT-OTHER', 'BUS-2', 'BUSINESS', 'ACTIVE', false);

        $response = $this->asOwner()->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => $this->syncQuery('scopeType', 'SYSTEM'),
        ])->assertOk();

        $this->assertSame(['CAT-SYSTEM'], array_map(
            fn (array $item): string => basename($item['document']['name']),
            array_values(array_filter($response->json(), fn (array $item): bool => isset($item['document']))),
        ));
    }

    public function test_unfiltered_query_is_limited_to_system_and_authorized_business_rows(): void
    {
        $this->insertCategory('CAT-SYSTEM', null, 'SYSTEM', 'ACTIVE', false);
        $this->insertCategory('CAT-OWN', 'BUS-1', 'BUSINESS', 'ACTIVE', false);
        $this->insertCategory('CAT-OTHER', 'BUS-2', 'BUSINESS', 'ACTIVE', false);

        $response = $this->asOwner()->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => ['from' => [['collectionId' => 'product_categories']]],
        ])->assertOk();

        $ids = array_map(
            fn (array $item): string => basename($item['document']['name']),
            array_values(array_filter($response->json(), fn (array $item): bool => isset($item['document']))),
        );
        sort($ids);
        $this->assertSame(['CAT-OWN', 'CAT-SYSTEM'], $ids);
    }

    public function test_get_document_rejects_another_business_record(): void
    {
        $this->insertCategory('CAT-OTHER', 'BUS-2', 'BUSINESS', 'ACTIVE', false);

        $this->asOwner()->getJson('/api/v1/sync/documents/product_categories/CAT-OTHER')
            ->assertForbidden();
    }

    public function test_user_specific_queries_and_document_reads_are_limited_to_the_authenticated_user(): void
    {
        $response = $this->asOwner()->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => ['from' => [['collectionId' => 'users']]],
        ])->assertOk();
        $this->assertSame(['OWNER-1'], array_map(
            fn (array $item): string => basename($item['document']['name']),
            array_values(array_filter($response->json(), fn (array $item): bool => isset($item['document']))),
        ));

        $this->asOwner()->getJson('/api/v1/sync/documents/users/OWNER-2')
            ->assertForbidden();
    }

    public function test_user_sync_cannot_change_its_own_role(): void
    {
        $this->asOwner()->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'projects/nubibilling-local/databases/(default)/documents/users/OWNER-1',
                    'fields' => SyncController::encodeFields([
                        'uid' => 'OWNER-1',
                        'role' => 'ADMIN',
                    ]),
                ],
            ]],
        ])->assertForbidden();
    }

    public function test_user_sync_cannot_self_assign_another_business(): void
    {
        $this->asOwner()->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'projects/nubibilling-local/databases/(default)/documents/users/OWNER-1',
                    'fields' => SyncController::encodeFields([
                        'uid' => 'OWNER-1',
                        'businessId' => 'BUS-2',
                    ]),
                ],
            ]],
        ])->assertForbidden();
    }

    public function test_outlet_filter_must_belong_to_the_authorized_business(): void
    {
        $this->asOwner()->postJson('/api/v1/sync/delta', [
            'business_id' => 'BUS-1',
            'outlet_id' => 'OUT-2',
        ])->assertForbidden();
    }

    public function test_authorized_catalogue_query_includes_a_tombstone_with_stable_id_and_time(): void
    {
        $this->insertCategory('CAT-DELETED', 'BUS-1', 'BUSINESS', 'INACTIVE', true);

        $response = $this->asOwner()->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => $this->syncQuery('businessId', 'BUS-1'),
        ])->assertOk();

        $fields = $response->json('0.document.fields');
        $this->assertSame('CAT-DELETED', basename($response->json('0.document.name')));
        $this->assertTrue($fields['isDeleted']['booleanValue']);
        $this->assertArrayHasKey('deletedAt', $fields);
    }

    public function test_structured_query_field_path_rejects_sql_expression_input(): void
    {
        $this->asOwner()->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => [
                'from' => [['collectionId' => 'product_categories']],
                'where' => [
                    'fieldFilter' => [
                        'field' => ['fieldPath' => "status' OR 1=1 --"],
                        'op' => 'EQUAL',
                        'value' => ['stringValue' => 'ACTIVE'],
                    ],
                ],
            ],
        ])->assertUnprocessable();
    }

    public function test_business_write_rejects_a_client_supplied_foreign_business_id(): void
    {
        $this->asOwner()->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'projects/nubibilling-local/databases/(default)/documents/product_categories/CAT-OTHER',
                    'fields' => SyncController::encodeFields([
                        'businessId' => 'BUS-2',
                        'scopeType' => 'BUSINESS',
                        'status' => 'ACTIVE',
                    ]),
                ],
            ]],
        ])->assertForbidden();

        $this->assertDatabaseMissing('product_categories', ['id' => 'CAT-OTHER']);
    }

    public function test_authorized_catalogue_tombstone_contains_stable_id_and_deletion_time(): void
    {
        $this->insertCategory('CAT-DELETED', 'BUS-1', 'BUSINESS', 'DELETED', true);

        $response = $this->asOwner()->postJson('/api/v1/sync/delta', [
            'business_id' => 'BUS-1',
            'since' => '2026-11-30T00:00:00+05:30',
        ])->assertOk();

        $this->assertSame(['CAT-DELETED'], $response->json('deleted.product_categories'));
        $this->assertSame('CAT-DELETED', $response->json('tombstones.product_categories.0.id'));
        $this->assertSame('BUS-1', $response->json('tombstones.product_categories.0.businessId'));
        $this->assertNotEmpty($response->json('tombstones.product_categories.0.deletedAt'));
    }

    public function test_unauthorized_business_tombstones_are_not_returned(): void
    {
        $this->insertCategory('CAT-DELETED-2', 'BUS-2', 'BUSINESS', 'DELETED', true);

        $this->asOwner()->postJson('/api/v1/sync/delta', [
            'business_id' => 'BUS-2',
            'since' => '2026-11-30T00:00:00+05:30',
        ])->assertForbidden();
    }

    public function test_repeated_tombstone_sync_is_idempotent(): void
    {
        $this->insertCategory('CAT-REPEAT', 'BUS-1', 'BUSINESS', 'DELETED', true);
        $payload = ['business_id' => 'BUS-1', 'since' => '2026-11-30T00:00:00+05:30'];

        $first = $this->asOwner()->postJson('/api/v1/sync/delta', $payload)->assertOk();
        $second = $this->asOwner()->postJson('/api/v1/sync/delta', $payload)->assertOk();

        $this->assertSame($first->json('deleted'), $second->json('deleted'));
        $this->assertSame($first->json('tombstones'), $second->json('tombstones'));
    }

    private function asOwner(): static
    {
        $user = new User;
        $user->forceFill([
            'id' => 'OWNER-1',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-1',
        ]);

        return $this->actingAs($user, 'sanctum');
    }

    private function syncQuery(string $field, string $value): array
    {
        return [
            'from' => [['collectionId' => 'product_categories']],
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => $field],
                    'op' => 'EQUAL',
                    'value' => ['stringValue' => $value],
                ],
            ],
        ];
    }

    private function insertCategory(string $id, ?string $businessId, string $scope, string $status, bool $deleted): void
    {
        DB::table('product_categories')->insert([
            'id' => $id,
            'business_id' => $businessId,
            'scope_type' => $scope,
            'category_id' => null,
            'status' => $status,
            'is_deleted' => $deleted,
            'payload' => json_encode(['fields' => [
                'businessId' => $businessId,
                'scopeType' => $scope,
                'status' => $status,
                'isDeleted' => $deleted,
            ]]),
            'created_at' => '2026-11-30 08:00:00',
            'updated_at' => '2026-11-30 10:00:00',
        ]);
    }

    public function test_staff_user_cannot_sync_unassigned_outlet_or_foreign_godown_stock(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('storage_locations', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('location_type')->nullable();
            $table->string('location_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        DB::table('outlets')->insert([
            ['id' => 'OUT-1B', 'business_id' => 'BUS-1', 'outlet_id' => 'OUT-1B', 'is_deleted' => 0],
        ]);
        DB::table('users')->insert([
            ['id' => 'STAFF-1', 'business_id' => 'BUS-1', 'role' => 'STAFF', 'status' => 'ACTIVE', 'is_deleted' => 0],
            ['id' => 'STAFF-EMPTY', 'business_id' => 'BUS-1', 'role' => 'STAFF', 'status' => 'ACTIVE', 'is_deleted' => 0],
        ]);
        DB::table('employees')->insert([
            'id' => 'EMP-1',
            'business_id' => 'BUS-1',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'uid' => ['stringValue' => 'STAFF-1'],
                'ownerUid' => ['stringValue' => 'OWNER-1'],
                'status' => ['stringValue' => 'ACTIVE'],
                'businessIds' => ['arrayValue' => ['values' => [['stringValue' => 'BUS-1']]]],
                'outletIds' => ['arrayValue' => ['values' => [['stringValue' => 'OUT-1']]]],
            ]]),
        ]);
        DB::table('storage_locations')->insert([
            [
                'id' => 'GDN-1',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['type' => ['stringValue' => 'GODOWN'], 'godownScope' => ['stringValue' => 'OUTLET'], 'outletId' => ['stringValue' => 'OUT-1']]]),
            ],
            [
                'id' => 'GDN-1B',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['type' => ['stringValue' => 'GODOWN'], 'godownScope' => ['stringValue' => 'OUTLET'], 'outletId' => ['stringValue' => 'OUT-1B']]]),
            ],
            [
                'id' => 'GDN-CENTRAL',
                'business_id' => 'BUS-1',
                'outlet_id' => null,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['type' => ['stringValue' => 'GODOWN'], 'godownScope' => ['stringValue' => 'CENTRAL']]]),
            ],
            [
                'id' => 'GDN-INACTIVE',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'status' => 'INACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['type' => ['stringValue' => 'GODOWN'], 'godownScope' => ['stringValue' => 'OUTLET'], 'outletId' => ['stringValue' => 'OUT-1'], 'status' => ['stringValue' => 'INACTIVE']]]),
            ],
        ]);
        DB::table('stock_balances')->insert([
            [
                'id' => 'SB-OUT-1',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'location_type' => 'OUTLET',
                'location_id' => 'OUT-1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['businessId' => 'BUS-1', 'outletId' => 'OUT-1', 'locationType' => 'OUTLET', 'locationId' => 'OUT-1', 'quantityOnHand' => 5000])]),
            ],
            [
                'id' => 'SB-GDN-1',
                'business_id' => 'BUS-1',
                'outlet_id' => null,
                'location_type' => 'GODOWN',
                'location_id' => 'GDN-1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['businessId' => 'BUS-1', 'locationType' => 'GODOWN', 'locationId' => 'GDN-1', 'quantityOnHand' => 7000])]),
            ],
            [
                'id' => 'SB-OUT-1B',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1B',
                'location_type' => 'OUTLET',
                'location_id' => 'OUT-1B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['businessId' => 'BUS-1', 'outletId' => 'OUT-1B', 'locationType' => 'OUTLET', 'locationId' => 'OUT-1B', 'quantityOnHand' => 9000])]),
            ],
            [
                'id' => 'SB-GDN-1B',
                'business_id' => 'BUS-1',
                'outlet_id' => null,
                'location_type' => 'GODOWN',
                'location_id' => 'GDN-1B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['businessId' => 'BUS-1', 'locationType' => 'GODOWN', 'locationId' => 'GDN-1B', 'quantityOnHand' => 11000])]),
            ],
            [
                'id' => 'SB-GDN-CENTRAL',
                'business_id' => 'BUS-1',
                'outlet_id' => null,
                'location_type' => 'GODOWN',
                'location_id' => 'GDN-CENTRAL',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['businessId' => 'BUS-1', 'locationType' => 'GODOWN', 'locationId' => 'GDN-CENTRAL', 'quantityOnHand' => 13000])]),
            ],
            [
                'id' => 'SB-GDN-INACTIVE',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'location_type' => 'GODOWN',
                'location_id' => 'GDN-INACTIVE',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['businessId' => 'BUS-1', 'outletId' => 'OUT-1', 'locationType' => 'GODOWN', 'locationId' => 'GDN-INACTIVE', 'quantityOnHand' => 4000])]),
            ],
            [
                'id' => 'SB-LEGACY-ORPHAN',
                'business_id' => 'BUS-1',
                'outlet_id' => null,
                'location_type' => 'OUTLET',
                'location_id' => '',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['businessId' => 'BUS-1', 'locationType' => 'OUTLET', 'quantityOnHand' => 2500])]),
            ],
        ]);

        $staff = new User;
        $staff->forceFill([
            'id' => 'STAFF-1',
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-1',
        ]);
        $staffEmpty = new User;
        $staffEmpty->forceFill([
            'id' => 'STAFF-EMPTY',
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-1',
        ]);

        // Cross-business assignedOutletIds must return empty array, never leak OUT-1 into BUS-2
        $perms = new EmployeePermissionService;
        $this->assertSame(['OUT-1'], $perms->assignedOutletIds($staff, 'BUS-1'));
        $this->assertSame([], $perms->assignedOutletIds($staff, 'BUS-2'));

        // Unassigned outlet delta blocked (403)
        $this->actingAs($staff, 'sanctum')->postJson('/api/v1/sync/delta', [
            'business_id' => 'BUS-1',
            'outlet_id' => 'OUT-1B',
        ])->assertForbidden();

        // Assigned outlet delta includes ONLY assigned counter + active assigned OUTLET godown
        // Excludes CENTRAL, INACTIVE, legacy null-outletId, and foreign OUTLET godown (even when outlet_id is NULL)
        $delta = $this->actingAs($staff, 'sanctum')->postJson('/api/v1/sync/delta', [
            'business_id' => 'BUS-1',
            'outlet_id' => 'OUT-1',
        ])->assertOk();
        $deltaIds = array_map(
            fn (array $d): string => basename($d['name']),
            $delta->json('changes.stock_balances') ?? []
        );
        sort($deltaIds);
        $this->assertSame(['SB-GDN-1', 'SB-OUT-1'], $deltaIds);

        // Delta storage_locations for STAFF also excludes GDN-CENTRAL, GDN-INACTIVE, GDN-1B
        $locDeltaIds = array_map(
            fn (array $d): string => basename($d['name']),
            $delta->json('changes.storage_locations') ?? []
        );
        sort($locDeltaIds);
        $this->assertSame(['GDN-1'], $locDeltaIds);

        // Delta without outlet_id as STAFF still restricts stock_balances strictly
        $deltaNoOutlet = $this->actingAs($staff, 'sanctum')->postJson('/api/v1/sync/delta', [
            'business_id' => 'BUS-1',
        ])->assertOk();
        $deltaNoOutletIds = array_map(
            fn (array $d): string => basename($d['name']),
            $deltaNoOutlet->json('changes.stock_balances') ?? []
        );
        sort($deltaNoOutletIds);
        $this->assertSame(['SB-GDN-1', 'SB-OUT-1'], $deltaNoOutletIds);

        // Business runQuery on stock_balances for STAFF also excludes NULL central/legacy/inactive/unassigned rows
        $queryRes = $this->actingAs($staff, 'sanctum')->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => [
                'from' => [['collectionId' => 'stock_balances']],
                'where' => [
                    'fieldFilter' => [
                        'field' => ['fieldPath' => 'businessId'],
                        'op' => 'EQUAL',
                        'value' => ['stringValue' => 'BUS-1'],
                    ],
                ],
            ],
        ])->assertOk();
        $queryIds = array_map(
            fn (array $item): string => basename($item['document']['name']),
            array_values(array_filter($queryRes->json(), fn (array $item): bool => isset($item['document'])))
        );
        sort($queryIds);
        $this->assertSame(['SB-GDN-1', 'SB-OUT-1'], $queryIds);

        // STAFF with zero assigned outlets fails closed (never bypasses outlet filter)
        $emptyQuery = $this->actingAs($staffEmpty, 'sanctum')->postJson('/api/v1/sync/documents:runQuery', [
            'structuredQuery' => [
                'from' => [['collectionId' => 'stock_balances']],
                'where' => [
                    'fieldFilter' => [
                        'field' => ['fieldPath' => 'businessId'],
                        'op' => 'EQUAL',
                        'value' => ['stringValue' => 'BUS-1'],
                    ],
                ],
            ],
        ])->assertOk();
        $emptyIds = array_values(array_filter($emptyQuery->json(), fn (array $item): bool => isset($item['document'])));
        $this->assertSame([], $emptyIds);

        // Direct document reads as STAFF: authorized passes, unauthorized/central/inactive/legacy rejected 403
        $this->actingAs($staff, 'sanctum')->getJson('/api/v1/sync/documents/stock_balances/SB-GDN-1')->assertOk();
        foreach (['SB-OUT-1B', 'SB-GDN-1B', 'SB-GDN-CENTRAL', 'SB-GDN-INACTIVE', 'SB-LEGACY-ORPHAN'] as $forbiddenId) {
            $this->actingAs($staff, 'sanctum')->getJson("/api/v1/sync/documents/stock_balances/{$forbiddenId}")->assertForbidden();
        }
        $this->actingAs($staff, 'sanctum')->getJson('/api/v1/sync/documents/storage_locations/GDN-CENTRAL')->assertForbidden();

        // STAFF commit without outletId cannot overwrite CENTRAL, legacy null, or unassigned Godown balance
        foreach ([
            ['id' => 'SB-GDN-CENTRAL', 'fields' => ['businessId' => 'BUS-1', 'locationType' => 'GODOWN', 'locationId' => 'GDN-CENTRAL', 'quantityOnHand' => 1]],
            ['id' => 'SB-GDN-1B', 'fields' => ['businessId' => 'BUS-1', 'locationType' => 'GODOWN', 'locationId' => 'GDN-1B', 'quantityOnHand' => 1]],
            ['id' => 'SB-LEGACY-ORPHAN', 'fields' => ['businessId' => 'BUS-1', 'locationType' => 'OUTLET', 'quantityOnHand' => 1]],
        ] as $attempt) {
            $this->actingAs($staff, 'sanctum')->postJson('/api/v1/sync/commit', [
                'writes' => [[
                    'update' => [
                        'name' => "projects/nubibilling-local/databases/(default)/documents/stock_balances/{$attempt['id']}",
                        'fields' => SyncController::encodeFields($attempt['fields']),
                    ],
                ]],
            ])->assertForbidden();
        }

        // OWNER retains access to CENTRAL Godown delta & direct read
        $this->asOwner()->getJson('/api/v1/sync/documents/stock_balances/SB-GDN-CENTRAL')->assertOk();

        // Commit on OUTLET-scoped Godown without explicit outletId resolves outlet_id automatically
        $this->asOwner()->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'projects/nubibilling-local/databases/(default)/documents/stock_balances/SB-GDN-1B-COMMIT',
                    'fields' => SyncController::encodeFields([
                        'businessId' => 'BUS-1',
                        'locationType' => 'GODOWN',
                        'locationId' => 'GDN-1B',
                        'quantityOnHand' => 3000,
                    ]),
                ],
            ]],
        ])->assertOk();
        $this->assertSame(
            'OUT-1B',
            DB::table('stock_balances')->where('id', 'SB-GDN-1B-COMMIT')->value('outlet_id')
        );
    }

    public function test_godown_reassignment_is_transactional_validates_outlet_and_rolls_back_on_failure(): void
    {
        Schema::create('storage_locations', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('location_type')->nullable();
            $table->string('location_id')->nullable();
            $table->decimal('quantity_on_hand', 15, 3)->default(0);
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->decimal('quantity', 15, 3)->default(0);
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        DB::table('outlets')->insert([
            ['id' => 'OUT-1B', 'business_id' => 'BUS-1', 'outlet_id' => 'OUT-1B', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['status' => ['stringValue' => 'ACTIVE']]])],
            ['id' => 'OUT-INACTIVE', 'business_id' => 'BUS-1', 'outlet_id' => 'OUT-INACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['status' => ['stringValue' => 'INACTIVE']]])],
        ]);
        DB::table('storage_locations')->insert([
            [
                'id' => 'GDN-R1',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'type' => 'GODOWN',
                    'name' => 'Reassignable Godown',
                    'code' => 'GD-01',
                    'godownScope' => 'OUTLET',
                    'outletId' => 'OUT-1',
                    'version' => 1,
                ]]),
            ],
            [
                'id' => 'GDN-BUS2',
                'business_id' => 'BUS-2',
                'outlet_id' => 'OUT-2',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['type' => 'GODOWN', 'godownScope' => 'OUTLET', 'outletId' => 'OUT-2']]),
            ],
        ]);
        DB::table('stock_balances')->insert([
            [
                'id' => 'SB-R1',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'location_type' => 'GODOWN',
                'location_id' => 'GDN-R1',
                'quantity_on_hand' => 42.500,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['outletId' => 'OUT-1', 'locationType' => 'GODOWN', 'locationId' => 'GDN-R1', 'quantityOnHand' => 42500]]),
            ],
            [
                'id' => 'SB-BUS2',
                'business_id' => 'BUS-2',
                'outlet_id' => 'OUT-2',
                'location_type' => 'GODOWN',
                'location_id' => 'GDN-BUS2',
                'quantity_on_hand' => 99.000,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['outletId' => 'OUT-2', 'locationType' => 'GODOWN', 'locationId' => 'GDN-BUS2', 'quantityOnHand' => 99000]]),
            ],
        ]);
        DB::table('stock_movements')->insert([
            'id' => 'MOV-1',
            'business_id' => 'BUS-1',
            'outlet_id' => 'OUT-1',
            'quantity' => 42.500,
        ]);

        // 1. Invalid, inactive, and cross-business destination outlets rejected 422 without mutating DB
        foreach (['OUT-DOES-NOT-EXIST', 'OUT-INACTIVE', 'OUT-2'] as $badOutlet) {
            $this->asOwner()->putJson('/api/v1/storage/locations/GDN-R1?business_id=BUS-1', [
                'godownScope' => 'OUTLET',
                'outletId' => $badOutlet,
            ])->assertStatus(422);
        }
        $this->assertSame('OUT-1', DB::table('storage_locations')->where('id', 'GDN-R1')->value('outlet_id'));
        $this->assertSame('OUT-1', DB::table('stock_balances')->where('id', 'SB-R1')->value('outlet_id'));

        // 2. Rollback atomicity: trigger failure on stock_balances rolls back storage_locations update completely
        DB::unprepared("CREATE TRIGGER fail_sb_cascade_test BEFORE UPDATE ON stock_balances BEGIN SELECT RAISE(ABORT, 'simulated cascade error'); END;");
        try {
            $this->asOwner()->putJson('/api/v1/storage/locations/GDN-R1?business_id=BUS-1', [
                'godownScope' => 'OUTLET',
                'outletId' => 'OUT-1B',
            ])->assertStatus(500);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS fail_sb_cascade_test;');
        }
        $this->assertSame('OUT-1', DB::table('storage_locations')->where('id', 'GDN-R1')->value('outlet_id'));
        $this->assertSame('OUT-1', DB::table('stock_balances')->where('id', 'SB-R1')->value('outlet_id'));

        // 3. Valid outlet-only update (even without repeating godownScope) succeeds atomically and preserves quantities & movements & BUS-2
        $ok = $this->asOwner()->putJson('/api/v1/storage/locations/GDN-R1?business_id=BUS-1', [
            'outletId' => 'OUT-1B',
        ])->assertOk();
        $this->assertSame('OUT-1B', $ok->json('data.outletId'));
        $this->assertSame('OUT-1B', DB::table('storage_locations')->where('id', 'GDN-R1')->value('outlet_id'));
        $this->assertSame('OUT-1B', DB::table('stock_balances')->where('id', 'SB-R1')->value('outlet_id'));
        $sbPayload = json_decode((string) DB::table('stock_balances')->where('id', 'SB-R1')->value('payload'), true);
        $this->assertSame('OUT-1B', $sbPayload['fields']['outletId'] ?? null);
        $this->assertSame(42500, $sbPayload['fields']['quantityOnHand'] ?? null);
        $this->assertEquals(42.5, (float) DB::table('stock_balances')->where('id', 'SB-R1')->value('quantity_on_hand'));
        $this->assertSame('OUT-1', DB::table('stock_movements')->where('id', 'MOV-1')->value('outlet_id'));
        $this->assertSame('OUT-2', DB::table('stock_balances')->where('id', 'SB-BUS2')->value('outlet_id'));
    }

    public function test_sync_commit_maps_inventory_batches_received_and_available_qty_without_null_error(): void
    {
        Schema::create('inventory_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('product_id')->nullable();
            $table->string('variant_id', 100)->nullable();
            $table->string('batch_number', 100)->nullable();
            $table->bigInteger('cost_per_base_unit')->nullable();
            $table->decimal('initial_quantity', 12, 3)->default(0.000);
            $table->decimal('remaining_quantity', 12, 3)->default(0.000);
            $table->date('mfg_date')->nullable();
            $table->date('exp_date')->nullable();
            $table->string('status')->default('AVAILABLE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        $this->asOwner()->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'projects/nubibilling-local/databases/(default)/documents/inventory_batches/BATCH-ADJ-1',
                    'fields' => SyncController::encodeFields([
                        'batchId' => 'BATCH-ADJ-1',
                        'tenantId' => 'OWNER-1',
                        'businessId' => 'BUS-1',
                        'outletId' => 'OUT-1',
                        'productId' => 'PROD-1',
                        'variantId' => 'VAR-1',
                        'internalBatchNo' => 'BAT-ADJ-001',
                        'receivedQty' => 3000,
                        'availableQty' => 3000,
                        'status' => 'AVAILABLE',
                        'isDeleted' => false,
                    ]),
                ],
            ]],
        ])->assertOk();

        $row = DB::table('inventory_batches')->where('id', 'BATCH-ADJ-1')->first();
        $this->assertNotNull($row);
        $this->assertSame('BAT-ADJ-001', $row->batch_number);
        $this->assertEquals(3000.0, (float) $row->initial_quantity);
        $this->assertEquals(3000.0, (float) $row->remaining_quantity);
    }

    public function test_storage_locations_index_and_show_strictly_scope_staff_and_preserve_owner_access(): void
    {
        if (! Schema::hasTable('employees')) {
            Schema::create('employees', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('business_id')->nullable();
                $table->boolean('is_deleted')->default(false);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('business_id')->nullable();
                $table->string('status')->default('ACTIVE');
                $table->boolean('is_deleted')->default(false);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('permissions')) {
            Schema::create('permissions', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('status')->default('ACTIVE');
                $table->boolean('is_deleted')->default(false);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('storage_locations')) {
            Schema::create('storage_locations', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('business_id')->nullable();
                $table->string('outlet_id')->nullable();
                $table->string('status')->default('ACTIVE');
                $table->boolean('is_deleted')->default(false);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('outlets', 'status')) {
            Schema::table('outlets', function (Blueprint $table): void {
                $table->string('status')->default('ACTIVE');
            });
        }

        DB::table('outlets')->insertOrIgnore([
            ['id' => 'OUT-1B', 'business_id' => 'BUS-1', 'outlet_id' => 'OUT-1B', 'is_deleted' => 0, 'status' => 'ACTIVE'],
        ]);
        DB::table('users')->insertOrIgnore([
            ['id' => 'STAFF-STORE', 'business_id' => 'BUS-1', 'role' => 'STAFF', 'status' => 'ACTIVE', 'is_deleted' => 0],
        ]);
        DB::table('permissions')->insert([
            ['id' => 'godown.read', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['permissionId' => 'godown.read', 'status' => 'ACTIVE'])],
            ['id' => 'godown.view', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['permissionId' => 'godown.view', 'status' => 'ACTIVE'])],
            ['id' => 'storage', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['permissionId' => 'storage', 'status' => 'ACTIVE'])],
            ['id' => 'rack.read', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['permissionId' => 'rack.read', 'status' => 'ACTIVE'])],
        ]);
        DB::table('roles')->insert([
            'id' => 'ROLE-STORE',
            'business_id' => 'BUS-1',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => [
                    'roleId' => 'ROLE-STORE',
                    'roleName' => 'Store Keeper',
                    'isActive' => true,
                    'status' => 'ACTIVE',
                    'permissions' => ['godown.read', 'godown.view', 'storage', 'rack.read'],
                ],
            ]),
        ]);
        DB::table('employees')->insert([
            'id' => 'EMP-STORE',
            'business_id' => 'BUS-1',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => [
                    'uid' => ['stringValue' => 'STAFF-STORE'],
                    'ownerUid' => ['stringValue' => 'OWNER-1'],
                    'status' => ['stringValue' => 'ACTIVE'],
                    'roleIds' => ['arrayValue' => ['values' => [['stringValue' => 'ROLE-STORE']]]],
                    'permissionIds' => ['arrayValue' => ['values' => [['stringValue' => 'godown.read'], ['stringValue' => 'godown.view']]]],
                    'businessIds' => ['arrayValue' => ['values' => [['stringValue' => 'BUS-1']]]],
                    'outletIds' => ['arrayValue' => ['values' => [['stringValue' => 'OUT-1']]]],
                ],
            ]),
        ]);

        DB::table('storage_locations')->insert([
            [
                'id' => 'LOC-OUT1-ACTIVE',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Outlet 1 Active Godown', 'type' => 'GODOWN', 'godownScope' => 'OUTLET', 'outletId' => 'OUT-1']]),
            ],
            [
                'id' => 'LOC-OUT1-NOTYPE',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                // Omit 'type' to prove index() never falls back to $row->status ('ACTIVE')
                'payload' => json_encode(['fields' => ['name' => 'Outlet 1 Default Type', 'godownScope' => 'OUTLET', 'outletId' => 'OUT-1']]),
            ],
            [
                'id' => 'LOC-CENTRAL',
                'business_id' => 'BUS-1',
                'outlet_id' => null,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Central Godown', 'type' => 'GODOWN', 'godownScope' => 'CENTRAL']]),
            ],
            [
                'id' => 'LOC-NULL-OUTLET',
                'business_id' => 'BUS-1',
                'outlet_id' => null,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Null Outlet Location', 'type' => 'GODOWN']]),
            ],
            [
                'id' => 'LOC-OUT1-INACTIVE',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'status' => 'INACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Inactive Outlet 1', 'type' => 'GODOWN', 'godownScope' => 'OUTLET', 'outletId' => 'OUT-1', 'status' => 'INACTIVE']]),
            ],
            [
                'id' => 'LOC-OUT1-DELETED',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1',
                'status' => 'ACTIVE',
                'is_deleted' => 1,
                'payload' => json_encode(['fields' => ['name' => 'Deleted Outlet 1', 'type' => 'GODOWN', 'godownScope' => 'OUTLET', 'outletId' => 'OUT-1']]),
            ],
            [
                'id' => 'LOC-OUT1B',
                'business_id' => 'BUS-1',
                'outlet_id' => 'OUT-1B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Foreign Outlet 1B', 'type' => 'GODOWN', 'godownScope' => 'OUTLET', 'outletId' => 'OUT-1B']]),
            ],
            [
                'id' => 'LOC-BUS2',
                'business_id' => 'BUS-2',
                'outlet_id' => 'OUT-2',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Cross Business Outlet', 'type' => 'GODOWN', 'godownScope' => 'OUTLET', 'outletId' => 'OUT-2']]),
            ],
        ]);

        $staff = (new User)->forceFill([
            'id' => 'STAFF-STORE',
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-1',
        ]);

        // 1. Standard index returns ONLY active OUT-1 locations; type defaults to GODOWN (never ACTIVE)
        $staffIndex = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/storage/locations?business_id=BUS-1')
            ->assertOk();
        $ids = array_column($staffIndex->json('data') ?? [], 'id');
        sort($ids);
        $this->assertSame(['LOC-OUT1-ACTIVE', 'LOC-OUT1-NOTYPE'], $ids);
        $noTypeEntry = collect($staffIndex->json('data'))->firstWhere('id', 'LOC-OUT1-NOTYPE');
        $this->assertSame('GODOWN', $noTypeEntry['type'] ?? null);

        // 2. ?all_outlets=true cannot widen STAFF visibility to CENTRAL, null, inactive, deleted, or OUT-1B
        $staffAllOutlets = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/storage/locations?business_id=BUS-1&all_outlets=true')
            ->assertOk();
        $allOutletIds = array_column($staffAllOutlets->json('data') ?? [], 'id');
        sort($allOutletIds);
        $this->assertSame(['LOC-OUT1-ACTIVE', 'LOC-OUT1-NOTYPE'], $allOutletIds);

        // 3. Unauthorized ?outlet_id=OUT-1B & cross-business are rejected with 403
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/storage/locations?business_id=BUS-1&outlet_id=OUT-1B')
            ->assertForbidden();
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/storage/locations?business_id=BUS-2')
            ->assertForbidden();

        // 4. Direct show(): allowed succeeds, forbidden locations fail 403 (soft-deleted returns 404)
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/storage/locations/LOC-OUT1-ACTIVE')
            ->assertOk();
        foreach (['LOC-CENTRAL', 'LOC-NULL-OUTLET', 'LOC-OUT1-INACTIVE', 'LOC-OUT1B', 'LOC-BUS2'] as $forbiddenId) {
            $this->actingAs($staff, 'sanctum')
                ->getJson("/api/v1/storage/locations/{$forbiddenId}")
                ->assertForbidden();
        }
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/storage/locations/LOC-OUT1-DELETED')
            ->assertNotFound();

        // 5. OWNER retains access across assigned OUTLET, CENTRAL, and INACTIVE locations
        $ownerIndex = $this->asOwner()
            ->getJson('/api/v1/storage/locations?business_id=BUS-1&all_outlets=1')
            ->assertOk();
        $ownerIds = array_column($ownerIndex->json('data') ?? [], 'id');
        $this->assertContains('LOC-OUT1-ACTIVE', $ownerIds);
        $this->assertContains('LOC-CENTRAL', $ownerIds);
        $this->assertContains('LOC-OUT1-INACTIVE', $ownerIds);
        $this->assertContains('LOC-OUT1B', $ownerIds);
        $this->assertNotContains('LOC-BUS2', $ownerIds);

        $this->asOwner()->getJson('/api/v1/storage/locations/LOC-CENTRAL')->assertOk();
    }
}
