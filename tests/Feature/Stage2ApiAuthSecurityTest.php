<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Stage2ApiAuthSecurityTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $staffA;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');

        Schema::create('users', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->default('OWNER');
            $table->string('status')->default('ACTIVE');
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->integer('version')->default(1);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('business_settings', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('user_complaints', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('complaint_code');
            $table->string('business_id')->nullable();
            $table->string('business_name')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('outlet_name')->nullable();
            $table->string('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('user_email')->nullable();
            $table->string('user_phone')->nullable();
            $table->string('subject');
            $table->string('category')->default('GENERAL');
            $table->string('priority')->default('MEDIUM');
            $table->text('description');
            $table->string('page_name')->nullable();
            $table->string('device_platform')->nullable();
            $table->string('app_version')->nullable();
            $table->text('error_summary')->nullable();
            $table->text('error_details')->nullable();
            $table->text('system_logs')->nullable();
            $table->string('attachment_url')->nullable();
            $table->string('attachment_name')->nullable();
            $table->text('attachment_data')->nullable();
            $table->string('status')->default('SUBMITTED');
            $table->text('admin_notes')->nullable();
            $table->text('resolution_summary')->nullable();
            $table->text('timeline')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('central_product_master_verified', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        $this->ownerA = new User;
        $this->ownerA->forceFill([
            'id' => 'USR-OWN-A',
            'name' => 'Owner Alpha',
            'email' => 'ownera@test.local',
            'phone' => '9111111111',
            'password' => Hash::make('Secret123!'),
            'business_id' => 'BUS-A',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        $this->ownerB = new User;
        $this->ownerB->forceFill([
            'id' => 'USR-OWN-B',
            'name' => 'Owner Beta',
            'email' => 'ownerb@test.local',
            'phone' => '9222222222',
            'password' => Hash::make('Secret123!'),
            'business_id' => 'BUS-B',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        $this->staffA = new User;
        $this->staffA->forceFill([
            'id' => 'USR-STF-A',
            'name' => 'Staff Alpha',
            'email' => 'staffa@test.local',
            'phone' => '9333333333',
            'password' => Hash::make('Secret123!'),
            'business_id' => 'BUS-A',
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        $this->admin = new User;
        $this->admin->forceFill([
            'id' => 'USR-ADMIN-1',
            'name' => 'Super User',
            'email' => 'super@test.local',
            'phone' => '9444444444',
            'password' => Hash::make('Secret123!'),
            'role' => 'SUPER_USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        DB::table('businesses')->insert([
            [
                'id' => 'BUS-A',
                'business_id' => 'BUS-A',
                'owner_uid' => 'USR-OWN-A',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['businessId' => 'BUS-A', 'ownerUid' => 'USR-OWN-A', 'businessName' => 'Alpha Store']]),
            ],
            [
                'id' => 'BUS-B',
                'business_id' => 'BUS-B',
                'owner_uid' => 'USR-OWN-B',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['businessId' => 'BUS-B', 'ownerUid' => 'USR-OWN-B', 'businessName' => 'Beta Store']]),
            ],
        ]);

        DB::table('outlets')->insert([
            ['id' => 'OUT-A', 'business_id' => 'BUS-A', 'outlet_id' => 'OUT-A', 'is_deleted' => 0],
            ['id' => 'OUT-B', 'business_id' => 'BUS-B', 'outlet_id' => 'OUT-B', 'is_deleted' => 0],
        ]);

        DB::table('employees')->insert([
            'id' => 'EMP-STF-A',
            'business_id' => 'BUS-A',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'employeeId' => 'EMP-STF-A',
                'uid' => 'USR-STF-A',
                'businessId' => 'BUS-A',
                'businessIds' => ['BUS-A'],
                'roleId' => 'ROLE-READ',
                'permissions' => ['product.read'],
                'status' => 'ACTIVE',
            ]]),
        ]);
    }

    private function samplePngBytes(int $w = 120, int $h = 90): string
    {
        $img = imagecreatetruecolor($w, $h);
        $col = imagecolorallocate($img, 20, 90, 180);
        imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, $col);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    public function test_unauthenticated_complaints_and_media_and_central_search_are_rejected(): void
    {
        $this->getJson('/api/v1/complaints')->assertUnauthorized();
        $this->postJson('/api/v1/complaints', ['subject' => 'x', 'description' => 'y'])->assertUnauthorized();
        $this->getJson('/api/v1/complaints/CMP-10001')->assertUnauthorized();
        $this->getJson('/api/v1/complaints/CMP-10001/attachment')->assertUnauthorized();

        $this->getJson('/api/v1/businesses/BUS-A/logo')->assertUnauthorized();
        $this->getJson('/api/v1/businesses/BUS-A/signature')->assertUnauthorized();
        $this->getJson('/api/v1/products/central/search?query=paint')->assertUnauthorized();
    }

    public function test_complaint_ownership_attachment_delivery_and_redirect_prevention(): void
    {
        $png = $this->samplePngBytes();

        // Owner A creates complaint with spoofed user_id, user_email, and external attachment_url
        $createResp = $this->actingAs($this->ownerA)->postJson('/api/v1/complaints', [
            'subject' => 'Printer timeout',
            'description' => 'Thermal printer failed on invoice print.',
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'user_id' => 'USR-OWN-B',
            'user_email' => 'spoofed@evil.local',
            'attachment_url' => 'https://evil.example/redirect-trap',
            'attachment_name' => '../../etc/passwd.png',
            'attachment_base64' => 'data:image/png;base64,'.base64_encode($png),
        ]);

        $createResp->assertStatus(200)
            ->assertJsonPath('data.user_id', 'USR-OWN-A')
            ->assertJsonPath('data.user_email', 'ownera@test.local')
            ->assertJsonPath('data.business_id', 'BUS-A');

        $complaintId = $createResp->json('data.id');
        $this->assertStringStartsWith('/api/v1/complaints/', (string) $createResp->json('data.attachment_url'));
        $this->assertStringNotContainsString('evil.example', (string) $createResp->json('data.attachment_url'));
        $this->assertStringNotContainsString('..', (string) $createResp->json('data.attachment_name'));

        // Cross-business creation is blocked
        $this->actingAs($this->ownerA)->postJson('/api/v1/complaints', [
            'subject' => 'Cross business',
            'description' => 'Trying BUS-B',
            'business_id' => 'BUS-B',
        ])->assertStatus(403);

        // Cross-business outlet is blocked
        $this->actingAs($this->ownerA)->postJson('/api/v1/complaints', [
            'subject' => 'Cross outlet',
            'description' => 'Trying OUT-B',
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-B',
        ])->assertStatus(403);

        // Owner A can view own complaint and attachment
        $this->actingAs($this->ownerA)->getJson("/api/v1/complaints/{$complaintId}")->assertOk();
        $attResp = $this->actingAs($this->ownerA)->get("/api/v1/complaints/{$complaintId}/attachment");
        $attResp->assertOk();
        $this->assertSame('nosniff', $attResp->headers->get('X-Content-Type-Options'));

        // Owner B cannot list, view, or download Owner A's complaint or attachment
        $this->actingAs($this->ownerB)->getJson('/api/v1/complaints?business_id=BUS-A')->assertStatus(403);
        $this->actingAs($this->ownerB)->getJson("/api/v1/complaints/{$complaintId}")->assertStatus(403);
        $this->actingAs($this->ownerB)->get("/api/v1/complaints/{$complaintId}/attachment")->assertStatus(403);
        $listB = $this->actingAs($this->ownerB)->getJson('/api/v1/complaints?user_email=ownera@test.local');
        $listB->assertOk()->assertJsonCount(0, 'data');

        // Staff A (same business) cannot read Owner A's personal complaint
        $this->actingAs($this->staffA)->getJson("/api/v1/complaints/{$complaintId}")->assertStatus(403);
        $this->actingAs($this->staffA)->get("/api/v1/complaints/{$complaintId}/attachment")->assertStatus(403);

        // SuperUser/Admin can view complaint and attachment
        $this->actingAs($this->admin)->getJson("/api/v1/complaints/{$complaintId}")->assertOk();
        $this->actingAs($this->admin)->get("/api/v1/complaints/{$complaintId}/attachment")->assertOk();

        // Legacy external attachment_url in DB must NEVER trigger an HTTP redirect
        DB::table('user_complaints')->insert([
            'id' => 'cmp-legacy-redirect',
            'complaint_code' => 'CMP-99999',
            'business_id' => 'BUS-A',
            'user_id' => 'USR-OWN-A',
            'user_email' => 'ownera@test.local',
            'subject' => 'Legacy',
            'description' => 'Legacy',
            'attachment_url' => 'https://attacker.example/phish',
            'attachment_data' => null,
            'status' => 'SUBMITTED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $legacyResp = $this->actingAs($this->ownerA)->get('/api/v1/complaints/cmp-legacy-redirect/attachment');
        $this->assertSame(404, $legacyResp->status());
    }

    public function test_business_logo_and_signature_require_auth_and_ownership(): void
    {
        $png = $this->samplePngBytes(140, 80);

        $this->actingAs($this->ownerA)->postJson('/api/v1/businesses/BUS-A/logo', [
            'logo_base64' => base64_encode($png),
        ])->assertOk();

        $this->actingAs($this->ownerA)->postJson('/api/v1/businesses/BUS-A/signature', [
            'signature_base64' => base64_encode($png),
        ])->assertOk();

        // Owner A can access
        $logoA = $this->actingAs($this->ownerA)->get('/api/v1/businesses/BUS-A/logo');
        $logoA->assertOk();
        $this->assertSame('nosniff', $logoA->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', (string) $logoA->headers->get('Cache-Control'));

        $this->actingAs($this->ownerA)->get('/api/v1/businesses/BUS-A/signature')->assertOk();

        // Owner B cannot access Owner A's logo or signature
        $this->actingAs($this->ownerB)->get('/api/v1/businesses/BUS-A/logo')->assertStatus(403);
        $this->actingAs($this->ownerB)->get('/api/v1/businesses/BUS-A/signature')->assertStatus(403);
    }

    public function test_read_only_permission_cannot_generate_barcodes_and_svg_master_upload_is_rejected(): void
    {
        // Staff with product.read cannot invoke mutating barcode generation
        $this->actingAs($this->staffA)
            ->postJson('/api/v1/products/barcodes/generate-missing', ['business_id' => 'BUS-A'])
            ->assertStatus(403);

        // SuperAdmin image upload rejects SVG XSS payloads
        $svg = UploadedFile::fake()->createWithContent('xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->actingAs($this->admin)
            ->post('/api/v1/superuser/master-data/upload-image', ['file' => $svg], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }
}
