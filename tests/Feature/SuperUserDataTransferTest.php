<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SuperUserDataTransferTest extends TestCase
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
            $table->string('status')->default('INACTIVE');
            $table->string('role')->default('USER');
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
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table) {
            $table->string('id', 255)->primary();
            $table->string('tenant_id', 255)->nullable();
            $table->string('business_id', 255)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table) {
            $table->string('id', 255)->primary();
            $table->string('business_id', 255)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->string('id', 255)->primary();
            $table->string('business_id', 255)->nullable();
            $table->string('tenant_id', 255)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->string('id', 255)->primary();
            $table->string('business_id', 255)->nullable();
            $table->string('tenant_id', 255)->nullable();
            $table->string('status', 100)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('app_user_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('session_id')->unique();
            $table->string('user_id')->nullable();
            $table->string('user_email')->nullable();
            $table->string('user_name')->nullable();
            $table->string('role')->nullable();
            $table->string('business_id')->nullable();
            $table->string('business_name')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('outlet_name')->nullable();
            $table->string('device_platform')->default('windows');
            $table->string('device_info')->nullable();
            $table->string('app_version')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('current_screen')->nullable();
            $table->string('current_action')->nullable();
            $table->string('status')->default('ONLINE');
            $table->timestamp('login_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('logout_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('app_remote_feature_flags', function (Blueprint $table) {
            $table->id();
            $table->string('feature_key')->unique();
            $table->string('feature_name')->nullable();
            $table->string('category')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->string('disabled_reason')->nullable();
            $table->string('min_app_version')->nullable();
            $table->string('target_business_id')->nullable();
            $table->string('target_platform')->nullable();
            $table->timestamps();
        });
    }

    private function createUserAccount(string $id, string $email, string $role = 'USER', string $status = 'ACTIVE'): User
    {
        $user = new User([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'phone' => '9'.str_pad((string) abs(crc32($email)), 9, '0', STR_PAD_LEFT),
            'password' => Hash::make('Secret@123'),
        ]);
        $user->id = $id;
        $user->role = $role;
        $user->status = $status;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function seedOwnerDataset(): array
    {
        $admin = $this->createUserAccount('su-1', 'superuser@test.com', 'SUPER_USER');
        $ownerA = $this->createUserAccount('owner-a', 'ownera@test.com', 'USER');
        $ownerB = $this->createUserAccount('owner-b', 'ownerb@test.com', 'USER');

        $now = now();
        DB::table('businesses')->insert([
            [
                'id' => 'biz-a',
                'tenant_id' => 'owner-a',
                'business_id' => 'biz-a',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['ownerUid' => ['stringValue' => 'owner-a'], 'businessName' => ['stringValue' => 'Shop A']]]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'biz-b',
                'tenant_id' => 'owner-b',
                'business_id' => 'biz-b',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['ownerUid' => ['stringValue' => 'owner-b'], 'businessName' => ['stringValue' => 'Shop B']]]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Seed 5 products for Owner A and 2 for Owner B to test keyset batch pagination
        for ($i = 1; $i <= 5; $i++) {
            DB::table('products')->insert([
                'id' => "prod-a-{$i}",
                'business_id' => 'biz-a',
                'tenant_id' => 'owner-a',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => "Product A{$i}"]]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        for ($i = 1; $i <= 2; $i++) {
            DB::table('products')->insert([
                'id' => "prod-b-{$i}",
                'business_id' => 'biz-b',
                'tenant_id' => 'owner-b',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => "Product B{$i}"]]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return compact('admin', 'ownerA', 'ownerB');
    }

    public function test_data_transfer_endpoints_require_active_admin(): void
    {
        $this->getJson('/api/v1/superuser/data-transfer/users')->assertStatus(401);

        $regular = $this->createUserAccount('reg-1', 'reg@test.com', 'USER');
        $token = $regular->createToken('reg')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/users')
            ->assertStatus(403);
    }

    public function test_per_user_batched_json_and_sql_export_isolates_tenant_and_paginates_cleanly(): void
    {
        ['admin' => $admin] = $this->seedOwnerDataset();
        $token = $admin->createToken('superuser')->plainTextToken;

        $manifest = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/manifest?scope=user&user_id=owner-a')
            ->assertOk()
            ->json('data');

        $tablesByName = collect($manifest['tables'])->keyBy('name');
        $this->assertSame(1, $tablesByName['users']['row_count']);
        $this->assertSame(1, $tablesByName['businesses']['row_count']);
        $this->assertSame(5, $tablesByName['products']['row_count']);

        // Export users chunk and verify password redaction
        $userChunk = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=user&user_id=owner-a&table=users&format=json&batch_size=10')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $userChunk['rows']);
        $this->assertSame('owner-a', $userChunk['rows'][0]['id']);
        $this->assertSame('[REDACTED]', $userChunk['rows'][0]['password']);

        // Paginate products in batches of 2 (5 total -> 2 + 2 + 1)
        $collectedIds = [];
        $cursor = null;
        $iterations = 0;
        do {
            $iterations++;
            $url = '/api/v1/superuser/data-transfer/export-chunk?scope=user&user_id=owner-a&table=products&format=json&batch_size=2';
            if ($cursor !== null) {
                $url .= '&after_cursor='.urlencode($cursor);
            }
            $chunk = $this->withToken($token)->getJson($url)->assertOk()->json('data');
            foreach ($chunk['rows'] as $row) {
                $collectedIds[] = $row['id'];
            }
            $cursor = $chunk['next_cursor'];
        } while ($chunk['has_more']);

        $this->assertSame(3, $iterations);
        $this->assertSame(['prod-a-1', 'prod-a-2', 'prod-a-3', 'prod-a-4', 'prod-a-5'], $collectedIds);

        // Verify SQL chunk export
        $sqlChunk = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=user&user_id=owner-a&table=products&format=sql&batch_size=10')
            ->assertOk()
            ->json('data');

        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS', (string) $sqlChunk['ddl']);
        $this->assertStringContainsString('prod-a-1', (string) $sqlChunk['sql']);
        $this->assertStringNotContainsString('prod-b-1', (string) $sqlChunk['sql']);
    }

    public function test_per_user_json_and_sql_import_restores_target_user_without_touching_others(): void
    {
        ['admin' => $admin] = $this->seedOwnerDataset();
        $token = $admin->createToken('superuser')->plainTextToken;

        // Export Owner A's products in SQL before deleting one
        $sqlChunk = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=user&user_id=owner-a&table=products&format=sql&batch_size=10')
            ->assertOk()
            ->json('data.sql');

        // Delete prod-a-1 and tamper with prod-b-1 untouched check
        DB::table('products')->where('id', 'prod-a-1')->delete();
        $this->assertFalse(DB::table('products')->where('id', 'prod-a-1')->exists());

        // JSON import containing both Owner A row and an injected Owner B row (should skip foreign row)
        $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'user',
                'target_user_id' => 'owner-a',
                'format' => 'json',
                'table' => 'products',
                'foreign_row_policy' => 'skip',
                'rows' => [
                    [
                        'id' => 'prod-a-1',
                        'business_id' => 'biz-a',
                        'tenant_id' => 'owner-a',
                        'status' => 'ACTIVE',
                        'is_deleted' => 0,
                        'payload' => ['fields' => ['name' => 'Restored A1']],
                    ],
                    [
                        'id' => 'prod-b-1',
                        'business_id' => 'biz-b',
                        'tenant_id' => 'owner-b',
                        'status' => 'ACTIVE',
                        'is_deleted' => 0,
                        'payload' => ['fields' => ['name' => 'Hacked B1']],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.processed', 1)
            ->assertJsonPath('data.skipped', 1);

        $this->assertTrue(DB::table('products')->where('id', 'prod-a-1')->exists());
        $this->assertStringContainsString(
            'Product B1',
            (string) DB::table('products')->where('id', 'prod-b-1')->value('payload')
        );

        // Delete again and test SQL import for Owner A (including CREATE TABLE IF NOT EXISTS DDL from exported file)
        DB::table('products')->where('id', 'prod-a-1')->delete();
        $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'user',
                'target_user_id' => 'owner-a',
                'format' => 'sql',
                'statements' => [
                    'CREATE TABLE IF NOT EXISTS `products` (`id` varchar(255) PRIMARY KEY);',
                    $sqlChunk,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.failed', 0)
            ->assertJsonPath('data.skipped', 1)
            ->assertJsonPath('data.processed_rows', 5);

        $this->assertTrue(DB::table('products')->where('id', 'prod-a-1')->exists());
    }

    public function test_whole_db_import_guards_dangerous_sql_and_requires_confirmation_for_clean_replace(): void
    {
        ['admin' => $admin] = $this->seedOwnerDataset();
        $token = $admin->createToken('superuser')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-prepare', [
                'scope' => 'whole_db',
                'mode' => 'clean_replace',
                'confirm_phrase' => 'WRONG PHRASE',
            ])
            ->assertStatus(422);

        $res = $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'whole_db',
                'format' => 'sql',
                'statements' => ['DROP DATABASE nubibilling;'],
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $res['failed']);
        $this->assertSame(0, $res['executed']);
    }

    public function test_online_client_local_sql_dump_flow_with_gzip_and_json_sql_download(): void
    {
        Storage::fake('local');
        ['admin' => $admin, 'ownerA' => $ownerA] = $this->seedOwnerDataset();

        $adminToken = $admin->createToken('superuser')->plainTextToken;
        $ownerToken = $ownerA->createToken('owner-client')->plainTextToken;

        // Owner logs in a live session
        $this->withToken($ownerToken)
            ->postJson('/api/v1/telemetry/login', [
                'session_id' => 'sess-live-a',
                'business_id' => 'biz-a',
            ])
            ->assertOk();

        auth()->forgetGuards();

        // SuperUser requests LocalSQL dump
        $jobId = $this->withToken($adminToken)
            ->postJson('/api/v1/superuser/data-transfer/sessions/sess-live-a/request-local-sql', [
                'batch_size' => 100,
            ])
            ->assertOk()
            ->json('data.job_id');

        $this->assertNotEmpty($jobId);

        auth()->forgetGuards();

        // Client heartbeat receives command + metadata
        $hb = $this->withToken($ownerToken)
            ->postJson('/api/v1/telemetry/heartbeat', [
                'session_id' => 'sess-live-a',
                'current_screen' => 'Dashboard',
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame('UPLOAD_LOCAL_SQL_DUMP', $hb['remote_command']);
        $this->assertSame($jobId, $hb['remote_command_meta']['job_id']);

        // Client uploads gzipped chunk for local_products
        $rowsJson = json_encode([
            ['remoteId' => 'prod-a-1', 'payloadJson' => '{"name":"Local A1"}', 'syncStatus' => 'SYNCED'],
        ]);
        $gzB64 = base64_encode((string) gzencode((string) $rowsJson));

        $this->withToken($ownerToken)
            ->postJson('/api/v1/telemetry/local-sql-chunk', [
                'session_id' => 'sess-live-a',
                'job_id' => $jobId,
                'table' => 'local_products',
                'chunk_index' => 0,
                'schema_sql' => 'CREATE TABLE local_products (remoteId TEXT PRIMARY KEY, payloadJson TEXT NOT NULL, syncStatus TEXT NOT NULL)',
                'rows_gzip_base64' => $gzB64,
                'is_final_chunk' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'READY');

        auth()->forgetGuards();

        // SuperUser polls status and downloads manifest + JSON + SQLite SQL + MySQL SQL
        $this->withToken($adminToken)
            ->getJson("/api/v1/superuser/data-transfer/local-sql/{$jobId}/status")
            ->assertOk()
            ->assertJsonPath('data.status', 'READY')
            ->assertJsonPath('data.total_rows', 1);

        $this->withToken($adminToken)
            ->getJson("/api/v1/superuser/data-transfer/local-sql/{$jobId}/download")
            ->assertOk()
            ->assertJsonPath('data.manifest.tables.local_products.row_count', 1);

        $this->withToken($adminToken)
            ->getJson("/api/v1/superuser/data-transfer/local-sql/{$jobId}/download?format=json&table=local_products&chunk_index=0")
            ->assertOk()
            ->assertJsonPath('data.rows.0.remoteId', 'prod-a-1');

        $sqlResp = $this->withToken($adminToken)
            ->getJson("/api/v1/superuser/data-transfer/local-sql/{$jobId}/download?format=sql_sqlite&table=local_products&chunk_index=0")
            ->assertOk()
            ->json('data');

        $this->assertStringContainsString('INSERT OR REPLACE INTO `local_products`', (string) $sqlResp['sql']);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS local_products', (string) $sqlResp['ddl']);
    }

    public function test_ordinary_admin_is_denied_from_all_data_transfer_endpoints(): void
    {
        ['ownerA' => $ownerA] = $this->seedOwnerDataset();
        $ordinaryAdmin = $this->createUserAccount('admin-ordinary', 'admin-ordinary@test.com', 'ADMIN');
        $adminToken = $ordinaryAdmin->createToken('ordinary-admin')->plainTextToken;

        DB::table('app_user_sessions')->insert([
            'session_id' => 'sess-admin-test',
            'user_id' => $ownerA->id,
            'status' => 'ONLINE',
            'last_heartbeat_at' => now(),
        ]);

        // #21-#24: Ordinary ADMIN must be denied whole-DB export, whole-DB import, clean-replace restore, SQL import, and local-sql
        $this->withToken($adminToken)->getJson('/api/v1/superuser/data-transfer/users')->assertForbidden();
        $this->withToken($adminToken)->getJson('/api/v1/superuser/data-transfer/manifest?scope=whole_db')->assertForbidden();
        $this->withToken($adminToken)->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&table=products&format=json')->assertForbidden();
        $this->withToken($adminToken)->postJson('/api/v1/superuser/data-transfer/import-prepare', [
            'scope' => 'whole_db',
            'mode' => 'clean_replace',
            'confirm_phrase' => 'RESTORE WHOLE DB',
        ])->assertForbidden();
        $this->withToken($adminToken)->postJson('/api/v1/superuser/data-transfer/import-chunk', [
            'scope' => 'whole_db',
            'format' => 'json',
            'table' => 'products',
            'rows' => [['id' => 'prod-hack', 'business_id' => 'biz-a']],
        ])->assertForbidden();
        $this->withToken($adminToken)->postJson('/api/v1/superuser/data-transfer/import-chunk', [
            'scope' => 'whole_db',
            'format' => 'sql',
            'statements' => ["INSERT INTO `products` (`id`, `business_id`) VALUES ('p1', 'biz-a');"],
        ])->assertForbidden();
        $this->withToken($adminToken)->postJson('/api/v1/superuser/data-transfer/sessions/sess-admin-test/request-local-sql')->assertForbidden();
        $this->withToken($adminToken)->getJson('/api/v1/superuser/data-transfer/local-sql/LSQL-TEST123/status')->assertForbidden();
        $this->withToken($adminToken)->getJson('/api/v1/superuser/data-transfer/local-sql/LSQL-TEST123/download')->assertForbidden();
    }

    public function test_whole_db_sql_import_blocks_dangerous_sql_set_and_protects_security_tables_and_forced_redaction(): void
    {
        ['admin' => $superUser, 'ownerA' => $ownerA] = $this->seedOwnerDataset();
        $token = $superUser->createToken('superuser')->plainTextToken;

        Schema::create('user_documents', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('user_id');
            $table->string('doc_type')->default('PAN');
            $table->string('number_encrypted')->nullable();
            $table->timestamps();
        });
        Schema::create('license_signing_keys', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->text('private_key')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_gateway_configs', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('gateway')->nullable();
            $table->string('key_secret')->nullable();
            $table->timestamps();
        });
        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->timestamps();
        });
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('gateway_signature')->nullable();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        DB::table('user_documents')->insert(['id' => 'doc-sec-1', 'user_id' => $ownerA->id, 'number_encrypted' => 'SECRET_PAN_123']);
        DB::table('license_signing_keys')->insert(['id' => 'key-1', 'private_key' => 'ED25519_PRIVATE_KEY_SECRET']);
        DB::table('payment_gateway_configs')->insert(['id' => 'pg-1', 'gateway' => 'RAZORPAY', 'key_secret' => 'RZP_SECRET_999']);
        DB::table('business_subscriptions')->insert(['id' => 'sub-1', 'business_id' => 'biz-a', 'status' => 'ACTIVE']);
        DB::table('subscription_payments')->insert(['id' => 'pay-1', 'business_id' => 'biz-a', 'gateway_signature' => 'SIG_SECRET']);
        DB::table('roles')->insert(['id' => 'role-1', 'payload' => json_encode(['name' => 'Cashier'])]);
        DB::table('permissions')->insert(['id' => 'perm-1', 'payload' => json_encode(['name' => 'sales'])]);

        // #29: redact_secrets=false cannot disable mandatory secret redaction
        $userExport = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&table=users&format=json&redact_secrets=0')
            ->assertOk()
            ->json('data.rows');
        $this->assertSame('[REDACTED]', $userExport[0]['password']);

        $docExport = $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&table=user_documents&format=json&redact_secrets=false')
            ->assertOk()
            ->json('data.rows');
        $this->assertSame('[REDACTED]', $docExport[0]['number_encrypted']);

        // #30: Signing keys & gateway configs cannot be exported even with include_system_tables=1
        $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&table=license_signing_keys&format=json&include_system_tables=1')
            ->assertStatus(422);
        $this->withToken($token)
            ->getJson('/api/v1/superuser/data-transfer/export-chunk?scope=whole_db&table=payment_gateway_configs&format=json&include_system_tables=1')
            ->assertStatus(422);

        // #26-#28: Dangerous SQL, SET statements, unsupported syntax, and stacked multi-statements are all rejected safely
        $dangerousStatements = [
            'DROP TABLE products;',
            'TRUNCATE TABLE products;',
            "DELETE FROM products WHERE id = 'prod-a-1';",
            'ALTER TABLE products ADD COLUMN evil TEXT;',
            "CREATE USER 'evil'@'%' IDENTIFIED BY 'pass';",
            "GRANT ALL PRIVILEGES ON *.* TO 'evil'@'%';",
            "REVOKE ALL PRIVILEGES ON *.* FROM 'evil'@'%';",
            'SHUTDOWN;',
            "LOAD DATA INFILE '/etc/passwd' INTO TABLE products;",
            "SELECT * INTO OUTFILE '/tmp/leak.txt' FROM users;",
            'SET GLOBAL max_connections = 999;',
            "SET @x = 'y';",
            "UPDATE users SET role = 'SUPER_USER' WHERE id = 'owner-a';",
            'CALL evil_proc();',
            "INSERT INTO `products` (`id`, `business_id`) VALUES ('prod-stacked', 'biz-a'); DROP TABLE products;",
        ];
        $sqlRes = $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'whole_db',
                'format' => 'sql',
                'statements' => $dangerousStatements,
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(0, $sqlRes['executed']);
        $this->assertSame(0, $sqlRes['processed_rows']);
        $this->assertSame(count($dangerousStatements), $sqlRes['failed']);
        $this->assertTrue(DB::table('products')->where('id', 'prod-a-1')->exists());
        $this->assertFalse(DB::table('products')->where('id', 'prod-stacked')->exists());
        $this->assertSame('USER', DB::table('users')->where('id', 'owner-a')->value('role'));

        // User-scope SET also rejected (never reaches DB::unprepared)
        $userSetRes = $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'user',
                'target_user_id' => 'owner-a',
                'format' => 'sql',
                'statements' => ['SET NAMES utf8mb4;'],
            ])
            ->assertOk()
            ->json('data');
        $this->assertSame(0, $userSetRes['executed']);
        $this->assertSame(1, $userSetRes['failed']);

        // Valid whole_db INSERT / REPLACE SQL restore of operational rows STILL succeeds via safe structured parser
        $validSqlRes = $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'whole_db',
                'format' => 'sql',
                'statements' => [
                    'CREATE TABLE IF NOT EXISTS `products` (`id` varchar(255) PRIMARY KEY);',
                    "INSERT INTO `products` (`id`, `business_id`, `tenant_id`, `status`, `is_deleted`) VALUES ('prod-whole-safe', 'biz-a', 'owner-a', 'ACTIVE', 0);",
                ],
            ])
            ->assertOk()
            ->json('data');
        $this->assertSame(1, $validSqlRes['executed']);
        $this->assertSame(1, $validSqlRes['processed_rows']);
        $this->assertSame(0, $validSqlRes['failed']);
        $this->assertTrue(DB::table('products')->where('id', 'prod-whole-safe')->exists());

        // #30: Security-sensitive tables cannot be overwritten via JSON or SQL import, nor can users.role escalate
        foreach (['license_signing_keys', 'payment_gateway_configs', 'business_subscriptions', 'subscription_payments', 'roles', 'permissions', 'app_remote_feature_flags'] as $protectedTable) {
            $this->withToken($token)
                ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                    'scope' => 'whole_db',
                    'format' => 'json',
                    'table' => $protectedTable,
                    'rows' => [['id' => 'tamper-1']],
                ])
                ->assertStatus(422);
        }

        // Users JSON import cannot elevate existing or newly inserted user to SUPER_USER/ADMIN
        $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'whole_db',
                'format' => 'json',
                'table' => 'users',
                'rows' => [
                    ['id' => 'owner-a', 'name' => 'Owner A Restored', 'role' => 'SUPER_USER', 'email' => 'ownera@test.com', 'phone' => '9000000001'],
                ],
            ])
            ->assertOk();
        $this->assertSame('USER', DB::table('users')->where('id', 'owner-a')->value('role'));

        $escNew = $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-chunk', [
                'scope' => 'whole_db',
                'format' => 'json',
                'table' => 'users',
                'rows' => [
                    ['id' => 'forged-su', 'name' => 'Forged', 'role' => 'SUPER_USER', 'email' => 'forged@test.com', 'phone' => '9000000999'],
                ],
            ])
            ->assertOk()
            ->json('data');
        $this->assertSame(1, $escNew['failed']);
        $this->assertFalse(DB::table('users')->where('id', 'forged-su')->exists());

        // #25 & Clean replace safety: protected licensing/payment/user/role tables survive clean_replace prepare
        $cleanRes = $this->withToken($token)
            ->postJson('/api/v1/superuser/data-transfer/import-prepare', [
                'scope' => 'whole_db',
                'mode' => 'clean_replace',
                'confirm_phrase' => 'RESTORE WHOLE DB',
                'include_system_tables' => true,
            ])
            ->assertOk()
            ->json('data');
        $this->assertContains('products', $cleanRes['tables']);
        $this->assertNotContains('license_signing_keys', $cleanRes['tables']);
        $this->assertNotContains('payment_gateway_configs', $cleanRes['tables']);
        $this->assertNotContains('business_subscriptions', $cleanRes['tables']);
        $this->assertNotContains('users', $cleanRes['tables']);
        $this->assertTrue(DB::table('license_signing_keys')->where('id', 'key-1')->exists());
        $this->assertTrue(DB::table('payment_gateway_configs')->where('id', 'pg-1')->exists());
        $this->assertTrue(DB::table('business_subscriptions')->where('id', 'sub-1')->exists());
        $this->assertTrue(DB::table('users')->where('id', 'owner-a')->exists());
    }
}
