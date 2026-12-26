<?php

namespace Tests\Feature;

use App\Models\TermsAndCondition;
use App\Models\User;
use App\Models\UserDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VoterKycRegistrationTest extends TestCase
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
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('user_device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->uuid('user_id');
            $table->string('token')->unique();
            $table->string('platform')->default('android');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('user_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('business_id', 100)->nullable();
            $table->string('category', 40)->default('SYSTEM');
            $table->string('type', 80)->default('general');
            $table->string('title', 255);
            $table->text('body');
            $table->string('target_screen', 80)->nullable();
            $table->longText('data')->nullable();
            $table->string('dedupe_key', 160)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Terms v1.0',
            'content' => '<p>Terms</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        DB::table('app_remote_feature_flags')->insert([
            'feature_key' => 'registration',
            'feature_name' => 'Registration',
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_registration_requires_voter_and_pan_while_aadhaar_is_optional(): void
    {
        // Missing voter_file -> 422
        $this->postJson('/api/v1/auth/register', [
            'name' => 'No Voter User',
            'email' => 'novoter@example.com',
            'phone' => '9876543210',
            'address' => '123 Main Street',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'terms_accepted' => true,
            'terms_version' => '1.0',
            'aadhaar_file' => UploadedFile::fake()->image('aadhaar.jpg'),
            'pan_file' => UploadedFile::fake()->image('pan.jpg'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['voter_file']);

        // With voter_file + pan_file and NO aadhaar_file -> 201 Created
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Voter Only User',
            'email' => 'voteronly@example.com',
            'phone' => '9876543211',
            'address' => '123 Main Street',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'terms_accepted' => true,
            'terms_version' => '1.0',
            'voter_file' => UploadedFile::fake()->image('voter.jpg'),
            'pan_file' => UploadedFile::fake()->image('pan.jpg'),
        ])->assertCreated();

        $user = User::where('email', 'voteronly@example.com')->firstOrFail();
        $this->assertDatabaseHas('user_documents', ['user_id' => $user->id, 'type' => 'VOTER', 'status' => 'PENDING']);
        $this->assertDatabaseHas('user_documents', ['user_id' => $user->id, 'type' => 'PAN', 'status' => 'PENDING']);
        $this->assertDatabaseMissing('user_documents', ['user_id' => $user->id, 'type' => 'AADHAAR']);
    }

    public function test_admin_can_activate_owner_with_approved_voter_and_pan_without_aadhaar(): void
    {
        $admin = new User;
        $admin->forceFill([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'phone' => '9999999999',
            'password' => Hash::make('AdminPass123!'),
            'role' => 'ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $admin->save();

        $owner = new User([
            'name' => 'Voter Owner',
            'email' => 'voterowner@example.com',
            'phone' => '9876543212',
            'password' => Hash::make('OwnerPass123!'),
            'email_verified_at' => now(),
        ]);
        $owner->status = 'INACTIVE';
        $owner->save();

        $voter = UserDocument::create([
            'user_id' => $owner->id,
            'type' => 'VOTER',
            'file_path' => 'documents/voter.jpg',
            'status' => 'PENDING',
        ]);
        $pan = UserDocument::create([
            'user_id' => $owner->id,
            'type' => 'PAN',
            'file_path' => 'documents/pan.jpg',
            'status' => 'PENDING',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/users/{$owner->id}/status", ['status' => 'ACTIVE'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACTIVATION_PREREQUISITE_FAILED');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/users/{$owner->id}/documents/{$voter->id}", [
                'status' => 'APPROVED',
                'number' => 'ABC1234567',
            ])->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/users/{$owner->id}/documents/{$pan->id}", [
                'status' => 'APPROVED',
                'number' => 'ABCDE1234F',
            ])->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/users/{$owner->id}/status", ['status' => 'ACTIVE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
    }
}
