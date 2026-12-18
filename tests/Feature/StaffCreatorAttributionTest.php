<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StaffCreatorAttributionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->unique();
            $table->text('address')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('password');
            $table->string('status')->default('INACTIVE');
            $table->string('role')->default('USER');
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->uuid('activated_by')->nullable();
            $table->string('created_by', 64)->nullable();
            $table->string('business_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('tokenable_type');
            $table->string('tokenable_id');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('user_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('type');
            $table->string('file_path');
            $table->string('status')->default('PENDING');
            $table->text('reject_reason')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('number_encrypted')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('user_device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->uuid('user_id');
            $table->string('fcm_token');
            $table->string('platform')->nullable();
            $table->timestamps();
        });

        DB::table('roles')->insert([
            [
                'id' => 'ROLE_BILLING_STAFF',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode([
                    'fields' => [
                        'roleId' => 'ROLE_BILLING_STAFF',
                        'roleName' => 'Billing Staff',
                        'permissions' => ['sales.create', 'billing'],
                        'isActive' => true,
                    ],
                ]),
            ],
            [
                'id' => 'ROLE_MANAGER',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode([
                    'fields' => [
                        'roleId' => 'ROLE_MANAGER',
                        'roleName' => 'Store Manager',
                        'permissions' => ['employee.create', 'staff.manage', 'sales.create', 'billing'],
                        'isActive' => true,
                    ],
                ]),
            ],
        ]);

        foreach (['employee.create', 'staff.manage', 'sales.create', 'billing'] as $permId) {
            DB::table('permissions')->insert([
                'id' => $permId,
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['permissionId' => $permId, 'status' => 'active']]),
            ]);
        }
    }

    public function test_superuser_accounts_list_shows_staff_owner_business_and_creator_attribution(): void
    {
        $admin = $this->createUser('Super User', 'super@example.com', 'ADMIN', 'ACTIVE');
        $owner = $this->createUser('Testing 1', 'feyeb60356@linuzer.com', 'USER', 'ACTIVE');

        UserDocument::create([
            'user_id' => $owner->id,
            'type' => 'AADHAAR',
            'file_path' => 'documents/aadhaar.pdf',
            'status' => 'APPROVED',
        ]);
        UserDocument::create([
            'user_id' => $owner->id,
            'type' => 'PAN',
            'file_path' => 'documents/pan.pdf',
            'status' => 'APPROVED',
        ]);

        DB::table('businesses')->insert([
            'id' => 'BUS-1',
            'business_id' => 'BUS-1',
            'owner_uid' => (string) $owner->id,
            'name' => 'Testing Mart',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => [
                    'businessId' => 'BUS-1',
                    'businessName' => 'Testing Mart',
                    'ownerUid' => (string) $owner->id,
                ],
            ]),
        ]);

        DB::table('outlets')->insert([
            'id' => 'OUT-1',
            'business_id' => 'BUS-1',
            'outlet_id' => 'OUT-1',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => [
                    'outletId' => 'OUT-1',
                    'businessId' => 'BUS-1',
                ],
            ]),
        ]);

        // 1. Owner creates Manager account using Owner login.
        $ownerToken = $owner->createToken('owner')->plainTextToken;
        $managerRes = $this->withToken($ownerToken)->postJson('/api/v1/employees', [
            'name' => 'Alice Manager',
            'email' => 'alice@example.com',
            'mobile' => '9876543211',
            'loginEnabled' => true,
            'password' => 'Pass12345!',
            'roleIds' => ['ROLE_MANAGER'],
            'businessIds' => ['BUS-1'],
            'outletIds' => ['OUT-1'],
        ]);
        $managerRes->assertCreated();
        $managerUid = $managerRes->json('data.uid');
        $this->assertSame((string) $owner->id, User::findOrFail($managerUid)->created_by);

        Auth::forgetGuards();

        // 2. Manager (non-owner login) creates John (Billing Staff) under Testing 1's business.
        $managerUser = User::findOrFail($managerUid);
        $managerToken = $managerUser->createToken('manager')->plainTextToken;
        $johnRes = $this->withToken($managerToken)->postJson('/api/v1/employees', [
            'name' => 'John',
            'email' => 'john@gmail.com',
            'mobile' => '+917319842282',
            'loginEnabled' => true,
            'password' => 'Pass12345!',
            'roleIds' => ['ROLE_BILLING_STAFF'],
            'businessIds' => ['BUS-1'],
            'outletIds' => ['OUT-1'],
        ]);
        $johnRes->assertCreated();
        $johnUid = $johnRes->json('data.uid');
        $this->assertSame((string) $managerUser->id, User::findOrFail($johnUid)->created_by);
        $this->assertSame((string) $owner->id, $johnRes->json('data.ownerUid'));

        Auth::forgetGuards();

        // 3. Superuser inspects accounts: John must clearly list Testing 1 as owner, Testing Mart as business,
        // Billing Staff as role, and Alice Manager as non-owner creator.
        $adminToken = $admin->createToken('admin')->plainTextToken;
        $listRes = $this->withToken($adminToken)->getJson('/api/v1/superuser/owners');
        $listRes->assertOk();

        $accounts = collect($listRes->json('data.owners'))->keyBy('id');
        $johnCard = $accounts->get($johnUid);
        $managerCard = $accounts->get($managerUid);
        $ownerCard = $accounts->get((string) $owner->id);

        $this->assertNotNull($johnCard);
        $this->assertTrue($johnCard['isStaff']);
        $this->assertSame('Billing Staff', $johnCard['staffRoleLabel']);
        $this->assertSame((string) $owner->id, $johnCard['ownerId']);
        $this->assertSame('Testing 1', $johnCard['ownerName']);
        $this->assertSame('feyeb60356@linuzer.com', $johnCard['ownerEmail']);
        $this->assertSame('Testing Mart', $johnCard['businessName']);
        $this->assertSame((string) $managerUser->id, $johnCard['createdBy']);
        $this->assertSame('Alice Manager', $johnCard['createdByName']);
        $this->assertSame('STAFF', $johnCard['createdByRole']);
        $this->assertFalse($johnCard['createdByOwner']);

        $this->assertNotNull($managerCard);
        $this->assertTrue($managerCard['isStaff']);
        $this->assertSame('Store Manager', $managerCard['staffRoleLabel']);
        $this->assertSame((string) $owner->id, $managerCard['createdBy']);
        $this->assertSame('OWNER', $managerCard['createdByRole']);
        $this->assertTrue($managerCard['createdByOwner']);

        $this->assertNotNull($ownerCard);
        $this->assertFalse($ownerCard['isStaff']);
        $this->assertSame('Testing Mart', $ownerCard['businessName']);

        // 4. Filtering by NON_OWNER_CREATED returns only John.
        $nonOwnerRes = $this->withToken($adminToken)
            ->getJson('/api/v1/superuser/owners?account_type=NON_OWNER_CREATED');
        $nonOwnerRes->assertOk()
            ->assertJsonCount(1, 'data.owners')
            ->assertJsonPath('data.owners.0.id', $johnUid);

        // 5. Searching by owner name ("Testing 1") returns owner + both staff accounts.
        $searchOwnerRes = $this->withToken($adminToken)
            ->getJson('/api/v1/superuser/owners?search=Testing+1');
        $searchOwnerRes->assertOk()
            ->assertJsonCount(3, 'data.owners');

        // 6. Superuser deactivates suspicious staff account (John) and can later re-activate it without owner KYC docs.
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/users/{$johnUid}/status", ['status' => 'INACTIVE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertFalse(User::findOrFail($johnUid)->isActive());
        $this->assertSame('inactive', DB::table('employees')->where('id', $johnRes->json('data.employeeId'))->value('status'));

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/users/{$johnUid}/status", ['status' => 'ACTIVE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
    }

    private function createUser(string $name, string $email, string $role, string $status): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'phone' => (string) random_int(9000000000, 9999999999),
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'status' => $status,
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $user->save();

        return $user;
    }
}
