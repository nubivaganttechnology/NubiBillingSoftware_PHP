<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JohnHardwareDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseSeederCredentialRemovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_does_not_create_admin_or_default_users_and_is_idempotent(): void
    {
        $this->assertSame(0, User::count());

        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class])
            ->assertExitCode(0);

        $this->assertSame(0, User::count());
        $this->assertNull(User::where('email', 'admin@nubibilling.com')->first());
        $this->assertNull(User::where('email', 'john@example.com')->first());
        $this->assertNull(User::where('email', 'arnaw@gmail.com')->first());
        $this->assertNull(User::where('email', 'aditya@gmail.com')->first());

        $appConfigCountFirst = DB::table('app_config')->count();
        $rolesCountFirst = DB::table('roles')->count();
        $permsCountFirst = DB::table('permissions')->count();
        $reasonsCountFirst = DB::table('return_reasons')->count();
        $btCountFirst = DB::table('business_types')->count();
        $bstCountFirst = DB::table('business_sub_types')->count();
        $catCountFirst = DB::table('product_categories')->count();
        $unitCountFirst = DB::table('units')->count();

        $this->assertSame(1, $appConfigCountFirst);
        $this->assertSame(10, $rolesCountFirst);
        $this->assertSame(81, $permsCountFirst);
        $this->assertSame(6, $reasonsCountFirst);
        $this->assertGreaterThanOrEqual(0, $btCountFirst);
        $this->assertGreaterThanOrEqual(0, $bstCountFirst);
        $this->assertGreaterThanOrEqual(0, $catCountFirst);
        $this->assertGreaterThanOrEqual(0, $unitCountFirst);

        // Operator customizes app_config/system maintenance state; second seed must preserve it.
        DB::table('app_config')->where('id', 'system')->update(['is_active' => 0]);

        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class])
            ->assertExitCode(0);

        $this->assertSame(0, User::count());
        $this->assertSame(0, (int) DB::table('app_config')->where('id', 'system')->value('is_active'));
        $this->assertSame($appConfigCountFirst, DB::table('app_config')->count());
        $this->assertSame($rolesCountFirst, DB::table('roles')->count());
        $this->assertSame($permsCountFirst, DB::table('permissions')->count());
        $this->assertSame($reasonsCountFirst, DB::table('return_reasons')->count());
        $this->assertSame($btCountFirst, DB::table('business_types')->count());
        $this->assertSame($bstCountFirst, DB::table('business_sub_types')->count());
        $this->assertSame($catCountFirst, DB::table('product_categories')->count());
        $this->assertSame($unitCountFirst, DB::table('units')->count());
    }

    public function test_database_seeder_preserves_existing_superadmin_and_admin_credentials_and_auth_works(): void
    {
        $superAdminSecret = 'ExistingSuperAdmin#991!';
        $adminSecret = 'ExistingAdmin#882!';

        $superAdmin = new User;
        $superAdmin->forceFill([
            'id' => (string) Str::uuid(),
            'name' => 'Existing Super Admin',
            'email' => 'preserved-superadmin@example.test',
            'phone' => '9800000001',
            'password' => Hash::make($superAdminSecret),
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $superAdmin->save();

        $admin = new User;
        $admin->forceFill([
            'id' => (string) Str::uuid(),
            'name' => 'Existing Admin',
            'email' => 'preserved-admin@example.test',
            'phone' => '9800000002',
            'password' => Hash::make($adminSecret),
            'role' => 'ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $admin->save();

        $beforeSuperHash = (string) $superAdmin->password;
        $beforeAdminHash = (string) $admin->password;

        $this->artisan('db:seed')->assertExitCode(0);
        $this->artisan('db:seed')->assertExitCode(0);

        $afterSuper = User::findOrFail($superAdmin->id);
        $afterAdmin = User::findOrFail($admin->id);

        $this->assertSame(2, User::count());
        $this->assertSame('SUPER_ADMIN', $afterSuper->role);
        $this->assertSame('ADMIN', $afterAdmin->role);
        $this->assertSame($beforeSuperHash, (string) $afterSuper->password);
        $this->assertSame($beforeAdminHash, (string) $afterAdmin->password);

        // Old hardcoded seeder accounts do not exist and cannot log in.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@nubibilling.com',
            'password' => 'AdminPass123!',
        ])->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'john@example.com',
            'password' => 'Secret123!',
        ])->assertStatus(401);

        // Existing superadmin authentication continues working cleanly.
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'preserved-superadmin@example.test',
            'password' => $superAdminSecret,
        ]);
        $loginRes->assertStatus(200)->assertJsonPath('success', true);
        $token = (string) $loginRes->json('data.token');
        $this->assertNotSame('', $token);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.email', 'preserved-superadmin@example.test')
            ->assertJsonPath('data.role', 'super_admin');
    }

    public function test_john_hardware_seeder_never_creates_users_or_resets_passwords_when_run_directly(): void
    {
        $existingOperatorPassword = 'OperatorChosen#771!';
        $existing = new User;
        $existing->forceFill([
            'id' => (string) Str::uuid(),
            'name' => 'Arnaw Existing',
            'email' => 'arnaw@gmail.com',
            'phone' => '9876523238',
            'password' => Hash::make($existingOperatorPassword),
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $existing->save();
        $beforeHash = (string) $existing->password;

        $this->seed(JohnHardwareDataSeeder::class);

        $this->assertSame(1, User::count());
        $after = User::findOrFail($existing->id);
        $this->assertSame($beforeHash, (string) $after->password);
        $this->assertFalse(Hash::check('Password123!', (string) $after->password));
        $this->assertNull(User::where('email', 'aditya@gmail.com')->first());
    }

    public function test_normal_user_registration_remains_operational(): void
    {
        Storage::fake('private');
        $activeTermsVersion = DB::table('terms_and_conditions')
            ->where('status', 'PUBLISHED')
            ->orderByDesc('published_at')
            ->value('version');
        if (! $activeTermsVersion) {
            DB::table('terms_and_conditions')->insert([
                'version' => '1.0',
                'title' => 'Standard Terms',
                'content' => '<p>Terms</p>',
                'status' => 'PUBLISHED',
                'published_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $activeTermsVersion = '1.0';
        }

        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Normal Seeder Check User',
            'email' => 'normal-register@example.test',
            'phone' => '9811112233',
            'address' => '100 Main St',
            'password' => 'ValidRegPass#554!',
            'password_confirmation' => 'ValidRegPass#554!',
            'terms_accepted' => true,
            'terms_version' => (string) $activeTermsVersion,
            'aadhaar_file' => UploadedFile::fake()->create('aadhaar.pdf', 120, 'application/pdf'),
            'pan_file' => UploadedFile::fake()->image('pan.jpg'),
        ]);

        $res->assertStatus(201)->assertJsonPath('success', true);
        $created = User::where('email', 'normal-register@example.test')->first();
        $this->assertNotNull($created);
        $this->assertSame('USER', $created->role);
        $this->assertSame('INACTIVE', $created->status);
    }
}
