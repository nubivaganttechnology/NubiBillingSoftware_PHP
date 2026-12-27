<?php

namespace Tests\Feature;

use App\Models\AppRelease;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();
        Storage::fake('private');

        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->default('USER');
            $table->string('status')->default('ACTIVE');
            $table->string('business_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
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

        Schema::create('email_otps', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('purpose')->default('REGISTRATION');
            $table->string('code_hash');
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('app_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('version');
            $table->string('channel')->default('stable');
            $table->string('platform')->default('win32-x64');
            $table->string('file_path');
            $table->string('file_name');
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('checksum_sha256')->nullable();
            $table->text('release_notes')->nullable();
            $table->boolean('is_mandatory')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_recalled')->default(false);
            $table->string('recall_reason')->nullable();
            $table->string('min_supported_version')->nullable();
            $table->boolean('database_migration_required')->default(false);
            $table->unsignedInteger('target_db_version')->default(1);
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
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
    }

    private function createVerifiedOwner(string $email = 'owner@test.local', string $role = 'USER'): User
    {
        $user = new User;
        $user->forceFill([
            'id' => 'USR-'.md5($email),
            'name' => 'Test Owner',
            'email' => $email,
            'phone' => '9876543210',
            'password' => Hash::make('StrongPass123!'),
            'role' => $role,
            'status' => 'ACTIVE',
            'business_id' => 'BUS-1',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $user->save();

        return $user;
    }

    public function test_api_and_web_security_headers_including_csp_and_cache_control(): void
    {
        $apiRes = $this->getJson('/api/v1/terms/current');
        $apiRes->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");

        $user = $this->createVerifiedOwner();
        $authRes = $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/me');
        $authRes->assertOk();
        $this->assertStringContainsString('no-store', (string) $authRes->headers->get('Cache-Control'));

        $webRes = $this->get('/');
        $webRes->assertOk()
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
        $this->assertStringContainsString("object-src 'none'", (string) $webRes->headers->get('Content-Security-Policy'));

        $checkoutUrl = URL::temporarySignedRoute('subscription.checkout.show', now()->addMinutes(10), ['paymentId' => 'pay-missing']);
        $checkoutRes = $this->get($checkoutUrl);
        $checkoutRes->assertHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        $this->assertStringContainsString('https://checkout.razorpay.com', (string) $checkoutRes->headers->get('Content-Security-Policy'));
    }

    public function test_request_guards_block_ips_trace_method_oversized_uri_and_oversized_payload(): void
    {
        // Blocked IP via cache
        Cache::put('security:blocked_ip:203.0.113.50', true, 60);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->getJson('/api/v1/terms/current')
            ->assertStatus(403)
            ->assertJson(['code' => 'IP_BLOCKED']);

        // Blocked IP via config
        config(['security.blocked_ips' => ['198.51.100.10']]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->getJson('/api/v1/terms/current')
            ->assertStatus(403)
            ->assertJson(['code' => 'IP_BLOCKED']);

        config(['security.blocked_ips' => []]);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        // TRACE method rejected
        $this->call('TRACE', '/api/v1/terms/current')
            ->assertStatus(405)
            ->assertJson(['code' => 'METHOD_NOT_ALLOWED']);

        // Oversized URI rejected
        config(['security.request_guards.max_uri_length' => 300]);
        $longQuery = str_repeat('a', 350);
        $this->getJson('/api/v1/terms/current?q='.$longQuery)
            ->assertStatus(414)
            ->assertJson(['code' => 'URI_TOO_LONG']);

        // Oversized JSON payload rejected
        config(['security.request_guards.max_json_body_bytes' => 1024]);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'a@b.com',
            'password' => str_repeat('x', 1500),
        ])->assertStatus(413)
            ->assertJson(['code' => 'PAYLOAD_TOO_LARGE']);
    }

    public function test_ota_download_and_sync_endpoints_enforce_rate_limits(): void
    {
        Storage::disk('private')->put('releases/app.zip', 'zip-bytes');
        $release = AppRelease::create([
            'version' => '1.0.0',
            'channel' => 'stable',
            'platform' => 'win32-x64',
            'file_path' => 'releases/app.zip',
            'file_name' => 'app.zip',
            'file_size' => 9,
            'checksum_sha256' => hash('sha256', 'zip-bytes'),
            'is_active' => true,
            'is_recalled' => false,
        ]);

        config(['security.rate_limits.ota_download_per_minute' => 2]);
        $this->get("/api/v1/updates/download/{$release->id}")->assertOk();
        $this->get("/api/v1/updates/download/{$release->id}")->assertOk();
        $throttledOta = $this->getJson("/api/v1/updates/download/{$release->id}");
        $throttledOta->assertStatus(429)
            ->assertJson(['code' => 'THROTTLED'])
            ->assertHeader('Retry-After');

        // Sync is no longer unlimited (Limit::none() replaced with safety ceiling)
        $user = $this->createVerifiedOwner('sync@test.local', 'OWNER');
        DB::table('businesses')->insert([
            'id' => 'BUS-1',
            'business_id' => 'BUS-1',
            'owner_uid' => $user->id,
            'is_deleted' => 0,
        ]);

        config(['security.rate_limits.sync_per_minute' => 60]);
        $syncLimiter = RateLimiter::limiter('sync');
        $this->assertIsCallable($syncLimiter);

        // Saturate sync limiter directly to verify middleware enforces it with 429 THROTTLED
        $syncKey = $user->id.'|127.0.0.1';
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit(md5('sync'.$syncKey), 60);
        }

        // Hit endpoint 61 times at most until 429 is returned
        $got429 = false;
        for ($i = 0; $i < 65; $i++) {
            $res = $this->actingAs($user, 'sanctum')->postJson('/api/v1/sync/delta', ['business_id' => 'BUS-1']);
            if ($res->status() === 429) {
                $res->assertJson(['code' => 'THROTTLED']);
                $got429 = true;
                break;
            }
        }
        $this->assertTrue($got429, 'Sync endpoint must enforce a safety rate-limit ceiling.');
    }

    public function test_login_brute_force_lockout_and_clear_on_success(): void
    {
        $this->createVerifiedOwner('brute@test.local');

        config([
            'security.rate_limits.login_per_minute' => 100,
            'security.rate_limits.login_ip_per_minute' => 100,
            'security.auth.lockout_max_attempts' => 3,
            'security.auth.lockout_decay_seconds' => 300,
        ]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'brute@test.local',
                'password' => 'WrongPassword!',
            ])->assertStatus(401)
                ->assertJson(['code' => 'INVALID_CREDENTIALS']);
        }

        // 4th attempt is locked out even before password check
        $lockedRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'brute@test.local',
            'password' => 'StrongPass123!',
        ]);
        $lockedRes->assertStatus(429)
            ->assertJson(['code' => 'TOO_MANY_LOGIN_ATTEMPTS'])
            ->assertHeader('Retry-After');

        // Clearing lockout allows valid login and clears failure counter
        RateLimiter::clear('login-lockout:pair:'.sha1('brute@test.local|127.0.0.1'));
        RateLimiter::clear('login-lockout:account:'.sha1('brute@test.local'));

        $this->postJson('/api/v1/auth/login', [
            'email' => 'brute@test.local',
            'password' => 'StrongPass123!',
        ])->assertOk();
    }

    public function test_forgot_password_prevents_user_enumeration_and_does_not_mail_nonexistent_or_staff(): void
    {
        $this->createVerifiedOwner('staff@test.local', 'STAFF');

        config(['security.auth.prevent_user_enumeration' => true]);

        $nonExistent = $this->postJson('/api/v1/auth/forgot-password/send-otp', [
            'email' => 'nobody@test.local',
        ]);
        $nonExistent->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'email' => 'nobody@test.local',
                    'expiresInMinutes' => 5,
                ],
            ]);

        $staff = $this->postJson('/api/v1/auth/forgot-password/send-otp', [
            'email' => 'staff@test.local',
        ]);
        $staff->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'email' => 'staff@test.local',
                    'expiresInMinutes' => 5,
                ],
            ]);

        Mail::assertNothingSent();
    }

    public function test_turnstile_verification_blocks_missing_or_invalid_tokens_when_enabled(): void
    {
        $this->createVerifiedOwner('turnstile@test.local');

        config([
            'security.turnstile.enabled' => true,
            'security.turnstile.secret_key' => 'test-secret-key',
            'security.turnstile.verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        ]);

        // Missing token fails closed
        $this->postJson('/api/v1/auth/login', [
            'email' => 'turnstile@test.local',
            'password' => 'StrongPass123!',
        ])->assertStatus(422)
            ->assertJson(['code' => 'TURNSTILE_FAILED']);

        Http::fakeSequence('challenges.cloudflare.com/*')
            ->push(['success' => false], 200)
            ->push(['success' => true], 200);

        // Invalid token fails
        $this->postJson('/api/v1/auth/login', [
            'email' => 'turnstile@test.local',
            'password' => 'StrongPass123!',
            'turnstile_token' => 'bad-token',
        ])->assertStatus(422)
            ->assertJson(['code' => 'TURNSTILE_FAILED']);

        // Valid token succeeds
        $this->postJson('/api/v1/auth/login', [
            'email' => 'turnstile@test.local',
            'password' => 'StrongPass123!',
            'turnstile_token' => 'good-token',
        ])->assertOk();
    }

    public function test_trusted_proxies_ignore_untrusted_forwarded_headers_by_default_and_disallow_wildcard(): void
    {
        $this->assertSame([], config('security.trusted_proxies'));

        // Spoofing X-Forwarded-For from an untrusted/blocked IP must not bypass IP blocking or alter client IP
        config(['security.blocked_ips' => ['198.51.100.77']]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->withHeaders([
                'X-Forwarded-For' => '203.0.113.10',
                'X-Forwarded-Host' => 'evil.example',
                'X-Forwarded-Proto' => 'https',
            ])
            ->getJson('/api/v1/terms/current')
            ->assertStatus(403)
            ->assertJson(['code' => 'IP_BLOCKED']);

        config(['security.blocked_ips' => []]);

        // Wildcard * must be ignored even if placed in config
        config(['security.trusted_proxies' => '*']);
        AppServiceProvider::configureTrustedProxies();

        $res = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.88'])
            ->withHeaders([
                'X-Forwarded-For' => '203.0.113.99',
                'X-Forwarded-Host' => 'evil.example',
            ])
            ->get('/');
        $res->assertOk();
        $this->assertSame('198.51.100.88', request()->ip());
        $this->assertNotSame('evil.example', request()->getHost());

        // Explicit proxy IP trusts X-Forwarded-For only from that proxy IP
        config(['security.trusted_proxies' => ['10.0.0.5']]);
        AppServiceProvider::configureTrustedProxies();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.44'])
            ->get('/')
            ->assertOk();
        $this->assertSame('203.0.113.44', request()->ip());

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.44'])
            ->get('/')
            ->assertOk();
        $this->assertSame('198.51.100.99', request()->ip());

        config(['security.trusted_proxies' => []]);
        AppServiceProvider::configureTrustedProxies();
    }
}
