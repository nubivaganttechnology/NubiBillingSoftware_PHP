<?php

namespace Tests\Feature;

use App\Auth\PepperedEloquentUserProvider;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\EmailOtp;
use App\Models\TermsAndCondition;
use App\Models\User;
use App\Services\PasswordSecurityService;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class PasswordSecurityHardeningTest extends TestCase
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
            $table->text('address')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('password');
            $table->string('role')->default('USER');
            $table->string('status')->default('INACTIVE');
            $table->string('business_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->uuid('activated_by')->nullable();
            $table->string('accepted_terms_version', 50)->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->string('created_by', 64)->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->rememberToken();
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

        Schema::create('email_otps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('purpose')->default('REGISTRATION');
            $table->string('code_hash');
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('terms_and_conditions', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 50)->unique();
            $table->string('title', 255);
            $table->longText('content');
            $table->string('status', 20)->default('DRAFT');
            $table->timestamp('published_at')->nullable();
            $table->string('created_by', 64)->nullable();
            $table->string('updated_by', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('app_remote_feature_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('feature_key')->unique();
            $table->string('feature_name');
            $table->text('description')->nullable();
            $table->string('category')->default('MODULE');
            $table->boolean('is_enabled')->default(true);
            $table->string('target_business_id')->nullable();
            $table->string('target_platform')->nullable();
            $table->string('min_app_version')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->string('updated_by')->nullable();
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

        config([
            'security.turnstile.enabled' => false,
            'security.password.driver' => 'bcrypt',
            'security.password.pepper' => 'active-test-pepper-secret-0123456789abcdef',
            'security.password.previous_peppers' => [],
            'security.password.allow_legacy_unpeppered_fallback' => true,
        ]);
    }

    public function test_registration_stores_peppered_hash_and_supports_long_passwords_and_login(): void
    {
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Terms v1.0',
            'content' => '<p>Terms</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        DB::table('app_remote_feature_flags')->insertOrIgnore([
            'feature_key' => 'registration',
            'feature_name' => 'User Registration',
            'is_enabled' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Longer than Bcrypt's 72-byte limit to prove HMAC pre-hashing preserves full password entropy
        $longPassword = str_repeat('LongPass9!', 9); // 90 bytes

        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Peppered Owner',
            'email' => 'peppered-owner@example.com',
            'phone' => '9876543210',
            'address' => '123 Main Road',
            'password' => $longPassword,
            'password_confirmation' => $longPassword,
            'terms_accepted' => true,
            'terms_version' => '1.0',
            'voter_file' => UploadedFile::fake()->image('voter.jpg'),
            'pan_file' => UploadedFile::fake()->image('pan.jpg'),
        ]);

        $res->assertCreated();

        $user = User::where('email', 'peppered-owner@example.com')->firstOrFail();

        // Stored hash must NOT verify as a plain unpeppered Bcrypt hash
        $this->assertFalse(Hash::check($longPassword, $user->password));
        $this->assertTrue(app(PasswordSecurityService::class)->verify($longPassword, $user->password));
        // Wrong suffix beyond byte 72 must NOT verify
        $this->assertFalse(app(PasswordSecurityService::class)->verify(substr($longPassword, 0, 72).'DIFFERENT', $user->password));

        $user->forceFill([
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'peppered-owner@example.com',
            'password' => $longPassword,
        ])->assertOk()
            ->assertJsonPath('data.user.email', 'peppered-owner@example.com');
    }

    public function test_pepper_rotation_and_legacy_unpeppered_hash_lazily_rehash_on_login(): void
    {
        $plain = 'RotatePass123!';
        $service = app(PasswordSecurityService::class);

        // 1. User hashed with an older rotated pepper
        config(['security.password.pepper' => 'old-pepper-v1']);
        $oldPepperedHash = $service->hash($plain);

        $rotatedUser = new User;
        $rotatedUser->forceFill([
            'name' => 'Rotated User',
            'email' => 'rotated@example.com',
            'phone' => '9876543211',
            'password' => $oldPepperedHash,
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $rotatedUser->save();

        // 2. Legacy user hashed without any pepper
        $legacyHash = Hash::make($plain);
        $legacyUser = new User;
        $legacyUser->forceFill([
            'name' => 'Legacy User',
            'email' => 'legacy@example.com',
            'phone' => '9876543212',
            'password' => $legacyHash,
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $legacyUser->save();

        // Rotate active pepper and keep old pepper in previous_peppers
        config([
            'security.password.pepper' => 'new-pepper-v2',
            'security.password.previous_peppers' => ['old-pepper-v1'],
        ]);

        // Rotated user logs in and gets lazily rehashed to new-pepper-v2
        $this->postJson('/api/v1/auth/login', [
            'email' => 'rotated@example.com',
            'password' => $plain,
        ])->assertOk();

        $rotatedUser->refresh();
        $this->assertNotSame($oldPepperedHash, $rotatedUser->password);
        $this->assertFalse(Hash::check($plain, $rotatedUser->password));
        // Even if previous_peppers is cleared later, the upgraded hash verifies under new-pepper-v2
        config(['security.password.previous_peppers' => []]);
        $this->assertTrue($service->verify($plain, $rotatedUser->password));

        // Legacy user logs in and gets lazily rehashed to new-pepper-v2
        $this->postJson('/api/v1/auth/login', [
            'email' => 'legacy@example.com',
            'password' => $plain,
        ])->assertOk();

        $legacyUser->refresh();
        $this->assertNotSame($legacyHash, $legacyUser->password);
        $this->assertFalse(Hash::check($plain, $legacyUser->password));
        $this->assertTrue($service->verify($plain, $legacyUser->password));
    }

    public function test_staff_password_validation_enforces_strength_and_stores_peppered_hash(): void
    {
        $owner = new User;
        $owner->forceFill([
            'name' => 'Business Owner',
            'email' => 'owner-staff@example.com',
            'phone' => '9876543213',
            'password' => app(PasswordSecurityService::class)->hash('OwnerPass123!'),
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $owner->save();

        DB::table('roles')->insert([
            'id' => 'ROLE_STAFF',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['roleId' => 'ROLE_STAFF', 'permissions' => ['inventory.view'], 'isActive' => true]]),
        ]);
        DB::table('businesses')->insert([
            'id' => 'BUS-STAFF-1',
            'name' => 'Staff Security Biz',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['businessId' => 'BUS-STAFF-1', 'ownerUid' => (string) $owner->id]]),
        ]);
        DB::table('outlets')->insert([
            'id' => 'OUT-STAFF-1',
            'business_id' => 'BUS-STAFF-1',
            'outlet_id' => 'OUT-STAFF-1',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['outletId' => 'OUT-STAFF-1', 'businessId' => 'BUS-STAFF-1']]),
        ]);

        // Weak passwords rejected on store
        foreach (['abc123', 'onlyletters', '12345678'] as $weak) {
            $this->actingAs($owner)->postJson('/api/v1/employees', [
                'name' => 'Weak Staff',
                'email' => 'weak-staff@example.com',
                'mobile' => '9876543214',
                'loginEnabled' => true,
                'password' => $weak,
                'roleIds' => ['ROLE_STAFF'],
                'businessIds' => ['BUS-STAFF-1'],
                'outletIds' => ['OUT-STAFF-1'],
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['password']);
        }

        // Valid staff password accepted and pepper-hashed
        $createRes = $this->actingAs($owner)->postJson('/api/v1/employees', [
            'name' => 'Strong Staff',
            'email' => 'strong-staff@example.com',
            'mobile' => '9876543215',
            'loginEnabled' => true,
            'password' => 'StaffPass123',
            'roleIds' => ['ROLE_STAFF'],
            'businessIds' => ['BUS-STAFF-1'],
            'outletIds' => ['OUT-STAFF-1'],
        ]);
        $createRes->assertCreated();
        $employeeId = $createRes->json('data.employeeId');

        $staffUser = User::where('email', 'strong-staff@example.com')->firstOrFail();
        $this->assertFalse(Hash::check('StaffPass123', $staffUser->password));
        $this->assertTrue(app(PasswordSecurityService::class)->verify('StaffPass123', $staffUser->password));

        // Weak password rejected on update
        $this->actingAs($owner)->putJson("/api/v1/employees/{$employeeId}", [
            'password' => 'short1',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Valid password accepted on update and logs in cleanly
        $this->actingAs($owner)->putJson("/api/v1/employees/{$employeeId}", [
            'password' => 'UpdatedStaff99',
        ])->assertOk();

        $staffUser->refresh();
        $this->assertFalse(Hash::check('UpdatedStaff99', $staffUser->password));

        $this->postJson('/api/v1/auth/login', [
            'email' => 'strong-staff@example.com',
            'password' => 'UpdatedStaff99',
        ])->assertOk();

        // Legacy staff with old 6-char unpeppered password can still log in and get lazily rehashed
        $legacyStaff = new User;
        $legacyStaff->forceFill([
            'name' => 'Legacy Staff',
            'email' => 'legacy-staff@example.com',
            'phone' => '9876543216',
            'password' => Hash::make('old6pw'),
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $legacyStaff->save();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'legacy-staff@example.com',
            'password' => 'old6pw',
        ])->assertOk();

        $legacyStaff->refresh();
        $this->assertFalse(Hash::check('old6pw', $legacyStaff->password));
        $this->assertTrue(app(PasswordSecurityService::class)->verify('old6pw', $legacyStaff->password));
    }

    public function test_otp_password_reset_peppers_password_and_revokes_all_sanctum_tokens(): void
    {
        $user = new User;
        $user->forceFill([
            'name' => 'OTP Owner',
            'email' => 'otp-owner@example.com',
            'phone' => '9876543217',
            'password' => app(PasswordSecurityService::class)->hash('OldOwnerPass1!'),
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $user->save();

        $oldToken = $user->createToken('auth-token', ['db:read'])->plainTextToken;
        $this->assertSame(1, $user->tokens()->count());

        $this->withToken($oldToken)->getJson('/api/v1/auth/me')->assertOk();

        $otp = '654321';
        EmailOtp::create([
            'email' => 'otp-owner@example.com',
            'purpose' => EmailOtp::PURPOSE_FORGOT_PASSWORD,
            'code_hash' => Hash::make($otp),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'created_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/forgot-password/reset', [
            'email' => 'otp-owner@example.com',
            'otp' => $otp,
            'password' => 'ResetOwnerPass9!',
        ])->assertOk();

        $user->refresh();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertFalse(Hash::check('ResetOwnerPass9!', $user->password));
        $this->assertTrue(app(PasswordSecurityService::class)->verify('ResetOwnerPass9!', $user->password));

        // Reset Sanctum auth guard cache before testing revoked token
        app('auth')->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'otp-owner@example.com',
            'password' => 'ResetOwnerPass9!',
        ])->assertOk();
    }

    public function test_production_requires_non_empty_pepper(): void
    {
        config([
            'app.env' => 'production',
            'security.password.pepper' => '',
            'security.password.require_pepper_in_production' => true,
        ]);

        $this->expectException(RuntimeException::class);
        app(PasswordSecurityService::class)->hash('ValidPass123!');
    }

    public function test_user_model_cast_peppers_plaintext_once_and_supports_argon2id(): void
    {
        $service = app(PasswordSecurityService::class);

        $user = new User;
        $user->forceFill([
            'name' => 'Cast Test User',
            'email' => 'cast-test@example.com',
            'phone' => '9876543218',
            'password' => 'PlainCastPass1!',
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $user->save();

        $this->assertFalse(Hash::check('PlainCastPass1!', $user->password));
        $this->assertTrue($service->verify('PlainCastPass1!', $user->password));

        // Assigning an already-hashed password must not double-hash it
        $existingHash = $user->password;
        $user->password = $existingHash;
        $user->save();
        $this->assertSame($existingHash, $user->password);

        if (defined('PASSWORD_ARGON2ID')) {
            config(['security.password.driver' => 'argon2id']);
            $argonHash = $service->hash('ArgonPass123!');
            $this->assertStringStartsWith('$argon2id$', $argonHash);
            $this->assertFalse(Hash::driver('argon2id')->check('ArgonPass123!', $argonHash));
            $this->assertTrue($service->verify('ArgonPass123!', $argonHash));

            // Cross-driver verification (bcrypt stored hash verified when driver is argon2id)
            $upgradeCheck = $service->verifyWithUpgradeCheck('PlainCastPass1!', $user->password);
            $this->assertTrue($upgradeCheck['verified']);
            $this->assertTrue($upgradeCheck['needs_rehash']);
        }
    }

    public function test_custom_auth_provider_validates_peppered_rotated_and_legacy_passwords_with_lazy_rehash(): void
    {
        $service = app(PasswordSecurityService::class);
        $provider = Auth::guard('web')->getProvider();
        $this->assertInstanceOf(PepperedEloquentUserProvider::class, $provider);

        // 1. Active peppered password
        $activeUser = new User;
        $activeUser->forceFill([
            'name' => 'Active Pepper User',
            'email' => 'provider-active@example.com',
            'phone' => '9876543220',
            'password' => $service->hash('ActiveProvider1!'),
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $activeUser->save();
        $activeOriginalHash = $activeUser->password;

        $this->assertFalse(Auth::guard('web')->attempt([
            'email' => 'provider-active@example.com',
            'password' => 'WrongPass1!',
        ]));
        $this->assertTrue(Auth::guard('web')->attempt([
            'email' => 'provider-active@example.com',
            'password' => 'ActiveProvider1!',
        ]));
        $activeUser->refresh();
        $this->assertSame($activeOriginalHash, $activeUser->password);
        Auth::guard('web')->logout();

        // Calling rehashPasswordIfRequired with invalid credentials and force=false must NOT corrupt password
        $provider->rehashPasswordIfRequired($activeUser, ['password' => 'WrongPass1!'], false);
        $activeUser->refresh();
        $this->assertSame($activeOriginalHash, $activeUser->password);

        // 2. Rotated previous pepper lazily upgrades to active pepper on Auth::attempt
        config(['security.password.pepper' => 'old-provider-pepper-v1']);
        $rotatedHash = $service->hash('RotatedProvider1!');
        $rotatedUser = new User;
        $rotatedUser->forceFill([
            'name' => 'Rotated Provider User',
            'email' => 'provider-rotated@example.com',
            'phone' => '9876543221',
            'password' => $rotatedHash,
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $rotatedUser->save();

        config([
            'security.password.pepper' => 'new-provider-pepper-v2',
            'security.password.previous_peppers' => ['old-provider-pepper-v1'],
        ]);

        $this->assertTrue(Auth::guard('web')->attempt([
            'email' => 'provider-rotated@example.com',
            'password' => 'RotatedProvider1!',
        ]));
        Auth::guard('web')->logout();

        $rotatedUser->refresh();
        $this->assertNotSame($rotatedHash, $rotatedUser->password);
        config(['security.password.previous_peppers' => []]);
        $this->assertTrue($service->verify('RotatedProvider1!', $rotatedUser->password));
        $this->assertFalse(Hash::check('RotatedProvider1!', $rotatedUser->password));

        // 3. Legacy unpeppered password lazily upgrades to active pepper on Auth::attempt
        $legacyHash = Hash::make('LegacyProvider1!');
        $legacyUser = new User;
        $legacyUser->forceFill([
            'name' => 'Legacy Provider User',
            'email' => 'provider-legacy@example.com',
            'phone' => '9876543222',
            'password' => $legacyHash,
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $legacyUser->save();

        $this->assertTrue(Auth::guard('web')->attempt([
            'email' => 'provider-legacy@example.com',
            'password' => 'LegacyProvider1!',
        ]));
        Auth::guard('web')->logout();

        $legacyUser->refresh();
        $this->assertNotSame($legacyHash, $legacyUser->password);
        $this->assertFalse(Hash::check('LegacyProvider1!', $legacyUser->password));
        $this->assertTrue($service->verify('LegacyProvider1!', $legacyUser->password));
    }

    public function test_filament_login_and_user_crud_use_peppered_passwords_without_double_hashing(): void
    {
        $service = app(PasswordSecurityService::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // 1. Existing peppered admin logs into Filament
        $admin = new User;
        $admin->forceFill([
            'name' => 'Filament Admin',
            'email' => 'filament-admin@example.com',
            'phone' => '9876543230',
            'password' => $service->hash('FilamentAdmin1!'),
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $admin->save();

        Livewire::test(FilamentLogin::class)
            ->fillForm([
                'email' => 'filament-admin@example.com',
                'password' => 'FilamentAdmin1!',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($admin);
        Auth::guard('web')->logout();

        // 2. Legacy unpeppered admin logs into Filament and gets lazily rehashed
        $legacyHash = Hash::make('LegacyAdmin1!');
        $legacyAdmin = new User;
        $legacyAdmin->forceFill([
            'name' => 'Legacy Filament Admin',
            'email' => 'filament-legacy@example.com',
            'phone' => '9876543231',
            'password' => $legacyHash,
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $legacyAdmin->save();

        Livewire::test(FilamentLogin::class)
            ->fillForm([
                'email' => 'filament-legacy@example.com',
                'password' => 'LegacyAdmin1!',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($legacyAdmin);
        $legacyAdmin->refresh();
        $this->assertNotSame($legacyHash, $legacyAdmin->password);
        $this->assertFalse(Hash::check('LegacyAdmin1!', $legacyAdmin->password));
        $this->assertTrue($service->verify('LegacyAdmin1!', $legacyAdmin->password));
        Auth::guard('web')->logout();

        // 3. Pepper rotation works through Filament login
        config(['security.password.pepper' => 'filament-pepper-v1']);
        $rotatedAdminHash = $service->hash('RotatedAdmin1!');
        $rotatedAdmin = new User;
        $rotatedAdmin->forceFill([
            'name' => 'Rotated Filament Admin',
            'email' => 'filament-rotated@example.com',
            'phone' => '9876543232',
            'password' => $rotatedAdminHash,
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $rotatedAdmin->save();

        config([
            'security.password.pepper' => 'filament-pepper-v2',
            'security.password.previous_peppers' => ['filament-pepper-v1'],
        ]);

        Livewire::test(FilamentLogin::class)
            ->fillForm([
                'email' => 'filament-rotated@example.com',
                'password' => 'RotatedAdmin1!',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $rotatedAdmin->refresh();
        $this->assertNotSame($rotatedAdminHash, $rotatedAdmin->password);
        config(['security.password.previous_peppers' => []]);
        $this->assertTrue($service->verify('RotatedAdmin1!', $rotatedAdmin->password));
        Auth::guard('web')->logout();

        // 4. Filament CreateUser hashes once with active pepper (no double-hash, no bypass)
        Livewire::actingAs($admin)
            ->test(CreateUser::class)
            ->fillForm([
                'name' => 'Filament Created User',
                'email' => 'filament-created@example.com',
                'phone' => '9876543233',
                'password' => 'CreatedViaFilament1!',
                'status' => 'ACTIVE',
                'role' => 'ADMIN',
                'email_verified_at' => now(),
                'activated_at' => now(),
                'version' => 1,
                'is_deleted' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::where('email', 'filament-created@example.com')->firstOrFail();
        $createdHash = $created->password;
        $this->assertFalse(Hash::check('CreatedViaFilament1!', $createdHash));
        $this->assertTrue($service->verify('CreatedViaFilament1!', $createdHash));

        // Activate account (status/role are intentionally guarded outside $fillable) and verify API + Filament login
        $created->forceFill([
            'status' => 'ACTIVE',
            'role' => 'ADMIN',
            'activated_at' => now(),
        ])->save();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'filament-created@example.com',
            'password' => 'CreatedViaFilament1!',
        ])->assertOk();

        // 5. Filament EditUser with blank password preserves existing hash intact
        Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $created->getRouteKey()])
            ->fillForm([
                'name' => 'Filament Updated Name',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $created->refresh();
        $this->assertSame('Filament Updated Name', $created->name);
        $this->assertSame($createdHash, $created->password);

        // 6. Filament EditUser with a new password peppers it once and invalidates old password
        Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $created->getRouteKey()])
            ->fillForm([
                'password' => 'EditedViaFilament2!',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $created->refresh();
        $this->assertNotSame($createdHash, $created->password);
        $this->assertFalse(Hash::check('EditedViaFilament2!', $created->password));
        $this->assertTrue($service->verify('EditedViaFilament2!', $created->password));

        $this->postJson('/api/v1/auth/login', [
            'email' => 'filament-created@example.com',
            'password' => 'CreatedViaFilament1!',
        ])->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'filament-created@example.com',
            'password' => 'EditedViaFilament2!',
        ])->assertOk();

        Auth::guard('web')->logout();

        Livewire::test(FilamentLogin::class)
            ->fillForm([
                'email' => 'filament-created@example.com',
                'password' => 'EditedViaFilament2!',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($created);
        Auth::guard('web')->logout();
    }
}
