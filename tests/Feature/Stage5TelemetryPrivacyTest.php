<?php

namespace Tests\Feature;

use App\Jobs\SendFcmNotificationJob;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Stage5TelemetryPrivacyTest extends TestCase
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
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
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

        Schema::create('businesses', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('app_user_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('session_id')->unique();
            $table->string('user_id');
            $table->string('user_email')->nullable();
            $table->string('user_name')->nullable();
            $table->string('role')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('device_platform')->nullable();
            $table->string('status')->default('ONLINE');
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamps();
        });

        Schema::create('app_remote_feature_flags', function (Blueprint $table) {
            $table->id();
            $table->string('feature_key')->unique();
            $table->string('feature_name');
            $table->string('category')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->string('disabled_reason')->nullable();
            $table->string('min_app_version')->nullable();
            $table->string('target_business_id')->nullable();
            $table->string('target_platform')->nullable();
        });

        Schema::create('system_error_analytics', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('UNRESOLVED');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('business_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->decimal('balance', 12, 2)->nullable();
            $table->timestamps();
        });
    }

    private function createUsers(): array
    {
        $ownerA = new User([
            'name' => 'Owner A',
            'email' => 'ownera@test.local',
            'phone' => '9900000001',
            'password' => Hash::make('Pass@123'),
            'business_id' => 'biz-a',
            'email_verified_at' => now(),
        ]);
        $ownerA->id = 'owner-a';
        $ownerA->status = 'ACTIVE';
        $ownerA->role = 'OWNER';
        $ownerA->save();

        $ownerB = new User([
            'name' => 'Owner B',
            'email' => 'ownerb@test.local',
            'phone' => '9900000002',
            'password' => Hash::make('Pass@123'),
            'business_id' => 'biz-b',
            'email_verified_at' => now(),
        ]);
        $ownerB->id = 'owner-b';
        $ownerB->status = 'ACTIVE';
        $ownerB->role = 'OWNER';
        $ownerB->save();

        $admin = new User([
            'name' => 'Super User',
            'email' => 'su@test.local',
            'phone' => '9900000099',
            'password' => Hash::make('Pass@123'),
            'email_verified_at' => now(),
        ]);
        $admin->id = 'su-1';
        $admin->status = 'ACTIVE';
        $admin->role = 'SUPER_USER';
        $admin->save();

        DB::table('businesses')->insert([
            ['id' => 'biz-a', 'business_id' => 'biz-a', 'owner_uid' => 'owner-a'],
            ['id' => 'biz-b', 'business_id' => 'biz-b', 'owner_uid' => 'owner-b'],
        ]);

        DB::table('app_user_sessions')->insert([
            [
                'session_id' => 'sess_owner_a_1',
                'user_id' => 'owner-a',
                'business_id' => 'biz-a',
                'status' => 'ONLINE',
                'last_heartbeat_at' => now(),
            ],
            [
                'session_id' => 'sess_owner_b_1',
                'user_id' => 'owner-b',
                'business_id' => 'biz-b',
                'status' => 'ONLINE',
                'last_heartbeat_at' => now(),
            ],
        ]);

        return ['ownerA' => $ownerA, 'ownerB' => $ownerB, 'admin' => $admin];
    }

    public function test_error_telemetry_requires_auth_rejects_cross_business_and_redacts_secrets(): void
    {
        ['ownerA' => $ownerA] = $this->createUsers();
        $tokenA = $ownerA->createToken('app')->plainTextToken;

        // Unauthenticated telemetry submission must be rejected
        $this->postJson('/api/v1/telemetry/error', [
            'problem_summary' => 'Crash report',
        ])->assertUnauthorized();

        // Cross-business error injection rejected
        $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/error', [
                'business_id' => 'biz-b',
                'problem_summary' => 'Injected biz error',
            ])
            ->assertForbidden();

        // Valid authenticated submission redacts secrets, PII, DSNs, paths, and truncates stack traces
        $frames = implode("\n", array_map(
            fn (int $i) => "#{$i} /Users/AliceDev/proj/file{$i}.dart:{$i}",
            range(0, 14)
        ));

        $res = $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/error', [
                'business_id' => 'biz-a',
                'user_email' => 'spoofed@evil.com',
                'user_name' => 'Spoofed Name',
                'problem_summary' => 'Sync failed for customer@mail.example',
                'raw_error' => 'Bearer jwt_secret_xyz on mysql://root:dbpass@127.0.0.1/app at C:\\Users\\LocalAdmin\\app.db',
                'stack_trace' => $frames,
                'metadata' => [
                    'customerName' => 'Private Buyer',
                    'grandTotal' => 15000,
                    'retry_count' => 4,
                ],
            ])
            ->assertOk();

        $row = DB::table('system_error_analytics')->where('id', $res->json('data.id'))->first();
        $this->assertNotNull($row);
        $payload = json_decode((string) $row->payload, true);

        $this->assertSame('owner-a', $payload['user_id']);
        $this->assertArrayNotHasKey('user_email', $payload);
        $this->assertArrayNotHasKey('user_name', $payload);
        $this->assertStringNotContainsString('jwt_secret_xyz', (string) $row->payload);
        $this->assertStringNotContainsString('dbpass', (string) $row->payload);
        $this->assertStringNotContainsString('LocalAdmin', (string) $row->payload);
        $this->assertStringNotContainsString('Private Buyer', (string) $row->payload);
        $this->assertStringNotContainsString('customer@mail.example', (string) $row->payload);
        $this->assertStringNotContainsString('AliceDev', (string) $row->payload);
        $this->assertSame('[REDACTED]', $payload['metadata']['customerName']);
        $this->assertSame('[REDACTED]', $payload['metadata']['grandTotal']);
        $this->assertSame(4, $payload['metadata']['retry_count']);
        $this->assertLessThanOrEqual(8, count(explode("\n", (string) $payload['stack_trace'])));
    }

    public function test_feature_flags_endpoint_returns_flags_for_authenticated_user(): void
    {
        ['ownerA' => $ownerA] = $this->createUsers();
        DB::table('app_remote_feature_flags')->insert([
            'feature_key' => 'offline_billing',
            'feature_name' => 'Offline Billing',
            'is_enabled' => true,
        ]);

        $tokenA = $ownerA->createToken('app')->plainTextToken;
        $this->withToken($tokenA)
            ->getJson('/api/v1/app/feature-flags?business_id=biz-a&platform=windows')
            ->assertOk()
            ->assertJsonPath('data.flags.offline_billing.enabled', true);
    }

    public function test_upload_sync_diagnostic_and_replay_controller_enforce_session_id_ownership_and_redaction(): void
    {
        Storage::fake('local');
        ['ownerA' => $ownerA, 'admin' => $admin] = $this->createUsers();
        $tokenA = $ownerA->createToken('app')->plainTextToken;
        $adminToken = $admin->createToken('su')->plainTextToken;

        // Path traversal rejected on upload & download & getRemoteDiagnostic
        $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/sync-diagnostic', [
                'session_id' => '../escape',
            ])
            ->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->getJson('/api/v1/superuser/sync/sessions/bad..escape/diagnostic')
            ->assertStatus(422);

        // Cannot overwrite another owner's diagnostic package
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/sync-diagnostic', [
                'session_id' => 'sess_owner_b_1',
                'metadata' => ['note' => 'hijack'],
            ])
            ->assertNotFound();

        // Owner A upload succeeds with PII/secrets/financials redacted on disk
        $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/sync-diagnostic', [
                'session_id' => 'sess_owner_a_1',
                'metadata' => [
                    'dbPath' => 'C:\\Users\\SecretUser\\db.sqlite',
                    'user_email' => 'ownera@test.local',
                ],
                'outbox_rows' => [
                    [
                        'id' => 1,
                        'entityType' => 'invoices',
                        'documentId' => 'INV-1',
                        'payloadJson' => json_encode(['customerName' => 'VIP Buyer', 'grandTotal' => 8800]),
                        'lastError' => 'Authorization: Bearer topSecretToken99',
                    ],
                ],
            ])
            ->assertOk();

        $stored = (string) Storage::disk('local')->get('sync_diagnostics/sess_owner_a_1.json');
        $this->assertStringNotContainsString('VIP Buyer', $stored);
        $this->assertStringNotContainsString('8800', $stored);
        $this->assertStringNotContainsString('topSecretToken99', $stored);
        $this->assertStringNotContainsString('SecretUser', $stored);
        $this->assertStringNotContainsString('ownera@test.local', $stored);

        // SuperUser mysql_comparison must also redact customers PII & balance
        DB::table('customers')->insert([
            'id' => 'cust-1',
            'tenant_id' => 'owner-a',
            'business_id' => 'biz-a',
            'name' => 'Customer Secret',
            'email' => 'cust@secret.example',
            'phone' => '9988776655',
            'balance' => 1234.50,
        ]);

        $this->app['auth']->forgetGuards();
        $diagRes = $this->withToken($adminToken)
            ->getJson('/api/v1/superuser/sync/sessions/sess_owner_a_1/diagnostic')
            ->assertOk();

        $diagBody = json_encode($diagRes->json('data'));
        $this->assertStringNotContainsString('Customer Secret', (string) $diagBody);
        $this->assertStringNotContainsString('cust@secret.example', (string) $diagBody);
        $this->assertStringNotContainsString('9988776655', (string) $diagBody);
        $this->assertStringNotContainsString('1234.5', (string) $diagBody);

        // Download endpoint sets nosniff and returns redacted content
        $dlRes = $this->withToken($adminToken)
            ->get('/api/v1/superuser/sync/sessions/sess_owner_a_1/download')
            ->assertOk();
        $this->assertSame('nosniff', $dlRes->headers->get('X-Content-Type-Options'));
    }

    public function test_upload_local_sql_chunk_blocks_sensitive_tables_and_redacts_rows(): void
    {
        Storage::fake('local');
        ['ownerA' => $ownerA] = $this->createUsers();
        $tokenA = $ownerA->createToken('app')->plainTextToken;

        Cache::put('local_sql_job:job_test_1', [
            'job_id' => 'job_test_1',
            'session_id' => 'sess_owner_a_1',
            'status' => 'UPLOADING',
        ], now()->addMinutes(30));

        // Sensitive biometric/token tables blocked
        $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/local-sql-chunk', [
                'session_id' => 'sess_owner_a_1',
                'job_id' => 'job_test_1',
                'table' => 'face_vault_entries',
                'chunk_index' => 0,
                'rows' => [['id' => '1', 'embedding' => 'secret']],
            ])
            ->assertStatus(422);

        // Customer chunk stored with PII/financials redacted and no user_email in manifest
        $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/local-sql-chunk', [
                'session_id' => 'sess_owner_a_1',
                'job_id' => 'job_test_1',
                'table' => 'local_customers',
                'chunk_index' => 0,
                'is_final_chunk' => true,
                'rows' => [
                    [
                        'id' => 'c-1',
                        'name' => 'Secret Buyer',
                        'phone' => '9876543210',
                        'balance' => 4500,
                    ],
                ],
            ])
            ->assertOk();

        $chunkRaw = (string) Storage::disk('local')->get('local_sql_dumps/job_test_1/chunks/local_customers__0.json');
        $manifestRaw = (string) Storage::disk('local')->get('local_sql_dumps/job_test_1/manifest.json');

        $this->assertStringNotContainsString('Secret Buyer', $chunkRaw);
        $this->assertStringNotContainsString('9876543210', $chunkRaw);
        $this->assertStringNotContainsString('4500', $chunkRaw);
        $this->assertStringNotContainsString('ownera@test.local', $manifestRaw);
    }

    public function test_report_error_dispatches_fcm_alert_to_active_superusers(): void
    {
        Queue::fake();
        config(['security.notifications.superuser_error_alert_enabled' => true]);

        ['ownerA' => $ownerA] = $this->createUsers();
        $tokenA = $ownerA->createToken('app')->plainTextToken;

        $superAdmin = new User([
            'name' => 'Platform SuperAdmin',
            'email' => 'superadmin@test.local',
            'phone' => '9900000098',
            'password' => Hash::make('Pass@123'),
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
        ]);
        $superAdmin->role = 'SUPER_ADMIN';
        $superAdmin->status = 'ACTIVE';
        $superAdmin->save();

        $this->withToken($tokenA)
            ->postJson('/api/v1/telemetry/error', [
                'business_id' => 'biz-a',
                'business_name' => 'Zara Enterprise',
                'page_name' => 'POS Checkout',
                'problem_summary' => 'Thermal printer socket closed unexpectedly',
                'device_platform' => 'android',
            ])
            ->assertOk();

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($superAdmin): bool {
            return in_array((string) $superAdmin->id, $job->userIds ?? [], true)
                && ($job->data['type'] ?? null) === 'new_error_log'
                && ($job->data['target_screen'] ?? null) === 'error_logs'
                && ($job->data['page_name'] ?? null) === 'POS Checkout'
                && ($job->data['business_name'] ?? null) === 'Zara Enterprise';
        });
    }
}
