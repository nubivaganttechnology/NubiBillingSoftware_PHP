<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Stage4SuperUserSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->unique();
            $table->string('password');
            $table->string('status')->default('ACTIVE');
            $table->string('role')->default('OWNER');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('business_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('tokenable_type');
            $table->string('tokenable_id');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('email_otps', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('otp_hash');
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('user_id')->nullable();
            $table->text('payload');
            $table->integer('last_activity');
        });

        Schema::create('user_documents', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('user_id');
            $table->string('doc_type')->default('PAN');
            $table->string('number_encrypted')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('app_user_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('session_id')->unique();
            $table->string('user_id');
            $table->string('status')->default('ONLINE');
            $table->string('device_platform')->nullable();
            $table->string('business_id')->nullable();
            $table->string('business_name')->nullable();
            $table->string('outlet_name')->nullable();
            $table->string('current_screen')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('logout_at')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('super_admin_id')->nullable();
            $table->string('module');
            $table->string('record_id');
            $table->string('action');
            $table->json('previous_values')->nullable();
            $table->json('updated_values')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->string('document_path')->nullable();
            $table->timestamps();
        });
    }

    private function seedActors(): array
    {
        $admin = new User([
            'name' => 'Super User',
            'email' => 'su@nubibill.local',
            'phone' => '9999000011',
            'password' => Hash::make('Secret@123'),
            'email_verified_at' => now(),
        ]);
        $admin->id = 'su-admin-1';
        $admin->status = 'ACTIVE';
        $admin->role = 'SUPER_USER';
        $admin->save();

        $owner = new User([
            'name' => 'Owner One',
            'email' => 'owner1@nubibill.local',
            'phone' => '9999000022',
            'password' => Hash::make('Secret@123'),
            'business_id' => 'biz-1',
            'email_verified_at' => now(),
        ]);
        $owner->id = 'owner-1';
        $owner->status = 'ACTIVE';
        $owner->role = 'OWNER';
        $owner->save();

        DB::table('products')->insert([
            'id' => 'prod-1',
            'business_id' => 'biz-1',
            'tenant_id' => 'owner-1',
            'is_deleted' => 0,
            'payload' => json_encode(['name' => 'Paint']),
        ]);

        DB::table('user_documents')->insert([
            'id' => 'doc-1',
            'user_id' => 'owner-1',
            'doc_type' => 'PAN',
            'number_encrypted' => 'SECRET_ENC_PAN_999',
        ]);

        DB::table('email_otps')->insert([
            'email' => 'owner1@nubibill.local',
            'otp_hash' => 'secret-otp-hash',
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => 'owner1@nubibill.local',
            'token' => 'secret-reset-token',
        ]);

        return ['admin' => $admin, 'owner' => $owner];
    }

    public function test_manifest_and_export_exclude_credential_tables_and_redact_encrypted_docs(): void
    {
        ['admin' => $admin] = $this->seedActors();
        $token = $admin->createToken('su-portal')->plainTextToken;

        $manifestRes = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/manifest?scope=whole_db&include_system_tables=1&include_empty=1')
            ->assertOk();

        $tables = collect($manifestRes->json('data.tables'))->pluck('name')->all();

        $this->assertNotContains('personal_access_tokens', $tables);
        $this->assertNotContains('password_reset_tokens', $tables);
        $this->assertNotContains('email_otps', $tables);
        $this->assertNotContains('sessions', $tables);
        $this->assertContains('products', $tables);

        // Attempting direct export-chunk on blocked credential tables must fail cleanly
        foreach (['personal_access_tokens', 'password_reset_tokens', 'email_otps', 'sessions'] as $blocked) {
            $this->withToken($token)
                ->getJson("/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&include_system_tables=1&table={$blocked}&format=json")
                ->assertStatus(422);
        }

        // Export user_documents with redact_secrets=1 must redact number_encrypted
        $docChunk = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&table=user_documents&format=json&redact_secrets=1')
            ->assertOk();

        $docRows = $docChunk->json('data.rows');
        $this->assertCount(1, $docRows);
        $this->assertSame('[REDACTED]', $docRows[0]['number_encrypted']);

        // Manifest call recorded an audit log entry
        $this->assertTrue(
            DB::table('audit_logs')->where('module', 'data_transfer_manifest')->exists()
        );
    }

    public function test_import_rejects_credential_and_session_tables_in_json_and_sql(): void
    {
        ['admin' => $admin, 'owner' => $owner] = $this->seedActors();
        $adminToken = $admin->createToken('su-portal')->plainTextToken;
        $ownerToken = $owner->createToken('owner-app')->plainTextToken;
        $this->assertNotEmpty($ownerToken);

        $beforeTokenCount = DB::table('personal_access_tokens')->count();

        // JSON import targeting blocked credential table
        $jsonImport = $this->withToken($adminToken)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'whole_db',
                'format' => 'json',
                'table' => 'personal_access_tokens',
                'rows' => [
                    [
                        'id' => 9999,
                        'tokenable_type' => User::class,
                        'tokenable_id' => 'owner-1',
                        'name' => 'injected',
                        'token' => hash('sha256', 'forged-token'),
                    ],
                ],
            ]);

        $this->assertContains($jsonImport->getStatusCode(), [422, 403, 200]);
        $this->assertSame($beforeTokenCount, DB::table('personal_access_tokens')->count());

        // SQL import attempting INSERT INTO personal_access_tokens / email_otps / password_reset_tokens
        $sqlImport = $this->withToken($adminToken)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'whole_db',
                'format' => 'sql',
                'statements' => [
                    "INSERT INTO `personal_access_tokens` (`id`, `tokenable_type`, `tokenable_id`, `name`, `token`) VALUES (9998, 'App\\\\Models\\\\User', 'owner-1', 'hacked', '".hash('sha256', 'x')."');",
                    "INSERT INTO `email_otps` (`email`, `otp_hash`) VALUES ('evil@test.local', 'bad');",
                ],
            ])
            ->assertOk();

        $this->assertSame(0, $sqlImport->json('data.processed_rows'));
        $this->assertGreaterThan(0, $sqlImport->json('data.skipped') + $sqlImport->json('data.failed'));
        $this->assertSame($beforeTokenCount, DB::table('personal_access_tokens')->count());
        $this->assertSame(1, DB::table('email_otps')->count());
    }

    public function test_terminate_session_revokes_sanctum_tokens_and_logs_audit(): void
    {
        ['admin' => $admin, 'owner' => $owner] = $this->seedActors();
        $adminToken = $admin->createToken('su-portal')->plainTextToken;
        $ownerToken = $owner->createToken('owner-device')->plainTextToken;

        DB::table('app_user_sessions')->insert([
            'session_id' => 'sess-live-1',
            'user_id' => $owner->id,
            'status' => 'ONLINE',
            'last_heartbeat_at' => now(),
        ]);

        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $owner->id)->count());

        $this->withToken($adminToken)
            ->postJson('/api/v1/superuser/sessions/sess-live-1/terminate')
            ->assertOk();

        $this->assertSame('TERMINATED', DB::table('app_user_sessions')->where('session_id', 'sess-live-1')->value('status'));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $owner->id)->count());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'TERMINATE')->exists());

        // Clear auth guard cache so Sanctum checks DB for the revoked token
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_non_admin_cannot_access_superuser_data_transfer(): void
    {
        ['owner' => $owner] = $this->seedActors();
        $ownerToken = $owner->createToken('owner-device')->plainTextToken;

        $this->withToken($ownerToken)
            ->getJson('/api/v1/superuser/data-transfer/manifest?scope=whole_db')
            ->assertForbidden();

        $this->withToken($ownerToken)
            ->postJson('/api/v1/superuser/sessions/sess-live-1/terminate')
            ->assertForbidden();
    }

    public function test_ordinary_admin_cannot_access_data_transfer_and_secret_redaction_is_forced(): void
    {
        ['admin' => $superUser] = $this->seedActors();
        $ordinaryAdmin = new User([
            'name' => 'Ordinary Admin',
            'email' => 'ordadmin@nubibill.local',
            'phone' => '9999000033',
            'password' => Hash::make('Secret@123'),
            'email_verified_at' => now(),
        ]);
        $ordinaryAdmin->id = 'ord-admin-1';
        $ordinaryAdmin->status = 'ACTIVE';
        $ordinaryAdmin->role = 'ADMIN';
        $ordinaryAdmin->save();

        $ordToken = $ordinaryAdmin->createToken('ord-admin')->plainTextToken;
        $suToken = $superUser->createToken('su-portal')->plainTextToken;

        $this->withToken($ordToken)
            ->getJson('/api/v1/superuser/data-transfer/manifest?scope=whole_db')
            ->assertForbidden();
        $this->withToken($ordToken)
            ->postJson('/api/v1/superuser/data-transfer/import-prepare', [
                'scope' => 'whole_db',
                'mode' => 'clean_replace',
                'confirm_phrase' => 'RESTORE WHOLE DB',
            ])
            ->assertForbidden();

        // Calling export-chunk with redact_secrets=0 still returns [REDACTED] for SuperUser
        auth()->forgetGuards();
        $docChunk = $this->withToken($suToken)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&table=user_documents&format=json&redact_secrets=0')
            ->assertOk();
        $this->assertSame('[REDACTED]', $docChunk->json('data.rows.0.number_encrypted'));
    }
}
