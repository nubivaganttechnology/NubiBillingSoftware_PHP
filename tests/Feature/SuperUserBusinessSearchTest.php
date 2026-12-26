<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SuperUserBusinessSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->unique();
            $table->string('password');
            $table->string('status')->default('ACTIVE');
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
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('owner_uid', 100)->nullable();
            $table->string('name', 255)->nullable();
            $table->string('status', 50)->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });
    }

    public function test_business_search_requires_platform_superuser_and_blocks_admin_and_regular_users(): void
    {
        $this->getJson('/api/v1/superuser/businesses/search')->assertUnauthorized();

        $owner = $this->createUser('Owner', 'owner@test.local', '9000000001', 'OWNER');
        $staff = $this->createUser('Staff', 'staff@test.local', '9000000002', 'STAFF');
        $admin = $this->createUser('Admin', 'admin@test.local', '9000000003', 'ADMIN');
        $superAdmin = $this->createUser('SuperAdmin', 'sa@test.local', '9000000004', 'SUPER_ADMIN');
        $superUser = $this->createUser('SuperUser', 'su@test.local', '9000000005', 'SUPER_USER');
        $developer = $this->createUser('Dev', 'dev@test.local', '9000000006', 'DEVELOPER');

        $this->withToken($owner->createToken('o')->plainTextToken)
            ->getJson('/api/v1/superuser/businesses/search')
            ->assertForbidden();

        Auth::forgetGuards();
        $this->withToken($staff->createToken('s')->plainTextToken)
            ->getJson('/api/v1/superuser/businesses/search')
            ->assertForbidden();

        Auth::forgetGuards();
        $this->withToken($admin->createToken('a')->plainTextToken)
            ->getJson('/api/v1/superuser/businesses/search')
            ->assertForbidden();

        foreach ([$superAdmin, $superUser, $developer] as $actor) {
            Auth::forgetGuards();
            $this->withToken($actor->createToken('su')->plainTextToken)
                ->getJson('/api/v1/superuser/businesses/search')
                ->assertOk()
                ->assertJsonPath('success', true);
        }
    }

    public function test_searches_by_id_name_emails_mobile_and_never_merges_multiple_or_duplicate_businesses(): void
    {
        $superAdmin = $this->createUser('SuperAdmin', 'sa@test.local', '9000000000', 'SUPER_ADMIN');
        $ownerA = $this->createUser('Rahul Sharma', 'rahul.login@example.com', '9876543210', 'OWNER');
        $ownerB = $this->createUser('Priya Verma', 'priya.login@example.com', '9123456789', 'OWNER');

        // Same owner owns two distinct businesses (never merge!)
        $this->insertBusiness(
            id: 'BUS-ALPHA-01',
            name: 'Sunrise Electronics',
            ownerUid: (string) $ownerA->id,
            email: 'billing@sunrise-elec.in',
            phone: '9876500001',
            status: 'active',
        );
        $this->insertBusiness(
            id: 'BUS-ALPHA-02',
            name: 'Sunrise Mart',
            ownerUid: (string) $ownerA->id,
            email: 'store2@sunrise-mart.in',
            phone: '9876500002',
            status: 'INACTIVE',
            isActive: false,
        );

        // Different owner has a duplicate business name ("Sunrise Electronics")
        $this->insertBusiness(
            id: 'BUS-BETA-99',
            name: 'Sunrise Electronics',
            ownerUid: (string) $ownerB->id,
            email: 'priya.shop@example.com',
            phone: '9123400099',
            status: 'SUSPENDED',
            firestoreEncoded: true,
        );

        $token = $superAdmin->createToken('su')->plainTextToken;

        // 1. Searching by owner login email returns BOTH of Rahul's businesses separately
        $resOwnerEmail = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?q=rahul.login@example.com');
        $resOwnerEmail->assertOk()
            ->assertJsonCount(2, 'data.businesses')
            ->assertJsonPath('data.pagination.total', 2);

        $ids = array_column($resOwnerEmail->json('data.businesses'), 'business_id');
        $this->assertEqualsCanonicalizing(['BUS-ALPHA-01', 'BUS-ALPHA-02'], $ids);

        // Verify sensitive user attributes are absent
        $first = $resOwnerEmail->json('data.businesses.0');
        $this->assertArrayNotHasKey('password', $first);
        $this->assertArrayNotHasKey('remember_token', $first);
        $this->assertSame('Rahul Sharma', $first['owner_name']);
        $this->assertSame('rahul.login@example.com', $first['owner_email']);

        // 2. Searching by duplicate business name returns both Rahul's and Priya's separate businesses
        $resDupName = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?q=sunrise+electronics');
        $resDupName->assertOk()->assertJsonCount(2, 'data.businesses');
        $dupIds = array_column($resDupName->json('data.businesses'), 'business_id');
        $this->assertEqualsCanonicalizing(['BUS-ALPHA-01', 'BUS-BETA-99'], $dupIds);

        // 3. Partial Business ID search
        $resPartialId = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?business_id=BETA-99');
        $resPartialId->assertOk()
            ->assertJsonCount(1, 'data.businesses')
            ->assertJsonPath('data.businesses.0.business_id', 'BUS-BETA-99')
            ->assertJsonPath('data.businesses.0.registered_email', 'priya.shop@example.com')
            ->assertJsonPath('data.businesses.0.owner_email', 'priya.login@example.com')
            ->assertJsonPath('data.businesses.0.business_status', 'SUSPENDED');

        // 4. Registered business email search
        $resRegEmail = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?email=store2@sunrise-mart.in');
        $resRegEmail->assertOk()
            ->assertJsonCount(1, 'data.businesses')
            ->assertJsonPath('data.businesses.0.business_id', 'BUS-ALPHA-02')
            ->assertJsonPath('data.businesses.0.business_status', 'INACTIVE');

        // 5. Partial mobile number search (both business phone & owner phone)
        $resPhone = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?phone=9123456789');
        $resPhone->assertOk()
            ->assertJsonCount(1, 'data.businesses')
            ->assertJsonPath('data.businesses.0.business_id', 'BUS-BETA-99');

        // 6. Status filter
        $resActiveOnly = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?status=ACTIVE');
        $resActiveOnly->assertOk()
            ->assertJsonCount(1, 'data.businesses')
            ->assertJsonPath('data.businesses.0.business_id', 'BUS-ALPHA-01');

        // 7. Pagination
        $resPage1 = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?per_page=2&page=1');
        $resPage1->assertOk()
            ->assertJsonCount(2, 'data.businesses')
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.pagination.last_page', 2);

        $resPage2 = $this->withToken($token)
            ->getJson('/api/v1/superuser/businesses/search?per_page=2&page=2');
        $resPage2->assertOk()
            ->assertJsonCount(1, 'data.businesses')
            ->assertJsonPath('data.pagination.current_page', 2);
    }

    public function test_owners_endpoint_returns_separate_businesses_and_matches_business_id_and_email(): void
    {
        $admin = $this->createUser('Admin', 'admin@test.local', '9000000001', 'ADMIN');
        $owner = $this->createUser('Multi Owner', 'multi@example.com', '9888888888', 'OWNER');

        $this->insertBusiness('BUS-M1', 'Shop One', (string) $owner->id, 'shop1@example.com', '9888800001', 'active');
        $this->insertBusiness('BUS-M2', 'Shop Two', (string) $owner->id, 'shop2@example.com', '9888800002', 'INACTIVE', false);

        $token = $admin->createToken('adm')->plainTextToken;

        $res = $this->withToken($token)
            ->getJson('/api/v1/superuser/owners?search=BUS-M2');
        $res->assertOk()
            ->assertJsonCount(1, 'data.owners')
            ->assertJsonPath('data.owners.0.id', (string) $owner->id)
            ->assertJsonCount(2, 'data.owners.0.businesses');

        $resEmail = $this->withToken($token)
            ->getJson('/api/v1/superuser/owners?search=shop1@example.com');
        $resEmail->assertOk()->assertJsonCount(1, 'data.owners');
    }

    private function createUser(string $name, string $email, string $phone, string $role): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $user->save();

        return $user;
    }

    private function insertBusiness(
        string $id,
        string $name,
        string $ownerUid,
        string $email,
        string $phone,
        string $status,
        bool $isActive = true,
        bool $firestoreEncoded = false,
    ): void {
        $fields = $firestoreEncoded
            ? [
                'businessId' => ['stringValue' => $id],
                'businessName' => ['stringValue' => $name],
                'ownerUid' => ['stringValue' => $ownerUid],
                'email' => ['stringValue' => $email],
                'phone' => ['stringValue' => $phone],
                'status' => ['stringValue' => $status],
                'isActive' => ['booleanValue' => $isActive],
            ]
            : [
                'businessId' => $id,
                'businessName' => $name,
                'ownerUid' => $ownerUid,
                'email' => $email,
                'phone' => $phone,
                'status' => $status,
                'isActive' => $isActive,
            ];

        DB::table('businesses')->insert([
            'id' => $id,
            'business_id' => $id,
            'owner_uid' => $ownerUid,
            'name' => $name,
            'status' => $status,
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => $fields]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
