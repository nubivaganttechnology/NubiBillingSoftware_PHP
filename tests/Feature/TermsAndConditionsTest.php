<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\TermsAndCondition;
use App\Models\User;
use App\Services\TermsHtmlSanitizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TermsAndConditionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Mail::fake();

        $usersMigration = require database_path('migrations/0001_01_01_000000_create_users_table.php');
        $usersMigration->up();

        $tokensMigration = require database_path('migrations/2026_10_23_031755_create_personal_access_tokens_table.php');
        $tokensMigration->up();

        $docsMigration = require database_path('migrations/2026_10_23_040000_create_user_documents_table.php');
        $docsMigration->up();

        $otpMigration = require database_path('migrations/2026_10_23_040001_create_email_otps_table.php');
        $otpMigration->up();

        $otpPurposeMigration = require database_path('migrations/2026_11_06_000000_add_purpose_to_email_otps_table.php');
        $otpPurposeMigration->up();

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

        DB::table('app_remote_feature_flags')->insert([
            'feature_key' => 'registration',
            'feature_name' => 'New User Registration',
            'description' => 'Allow new user accounts to register.',
            'category' => 'SYSTEM',
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('super_admin_id', 255)->nullable();
            $table->string('module', 100)->nullable();
            $table->string('record_id', 255)->nullable();
            $table->string('action', 50)->nullable();
            $table->json('previous_values')->nullable();
            $table->json('updated_values')->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        $termsMigration = require database_path('migrations/2026_12_01_000001_create_terms_and_conditions_tables.php');
        $termsMigration->up();
    }

    private function createSuperAdmin(string $email = 'superadmin@nubibilling.com'): User
    {
        $admin = new User;
        $admin->forceFill([
            'name' => 'Super Admin',
            'email' => $email,
            'phone' => '9999999991',
            'password' => Hash::make('AdminPass123!'),
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $admin->save();

        return $admin;
    }

    private function createRegularUser(string $email = 'user@example.com', string $phone = '9876543200'): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Regular User',
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('UserPass123!'),
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $user->save();

        return $user;
    }

    private function validRegistrationPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Rahul Sharma',
            'email' => 'rahul@example.com',
            'phone' => '9876543210',
            'address' => '123 Market Road, Jaipur',
            'password' => 'Secret123',
            'password_confirmation' => 'Secret123',
            'aadhaar_file' => UploadedFile::fake()->create('aadhaar.pdf', 200, 'application/pdf'),
            'pan_file' => UploadedFile::fake()->image('pan.jpg'),
        ], $overrides);
    }

    public function test_public_api_returns_current_published_terms(): void
    {
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'NubiBilling Terms v1',
            'content' => '<h2>Terms</h2><p>Published terms body.</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
            'created_by' => 'admin-1',
            'updated_by' => 'admin-1',
        ]);

        foreach (['/api/terms/current', '/api/v1/terms/current'] as $endpoint) {
            $res = $this->getJson($endpoint);
            $res->assertOk()
                ->assertJson([
                    'success' => true,
                    'data' => [
                        'version' => '1.0',
                        'title' => 'NubiBilling Terms v1',
                        'content' => '<h2>Terms</h2><p>Published terms body.</p>',
                    ],
                ])
                ->assertJsonMissingPath('data.status')
                ->assertJsonMissingPath('data.created_by')
                ->assertJsonMissingPath('data.updated_by');
        }
    }

    public function test_public_api_never_exposes_drafts(): void
    {
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Secret Draft Terms',
            'content' => '<p>Unpublished draft content.</p>',
            'status' => TermsAndCondition::STATUS_DRAFT,
            'created_by' => 'admin-1',
        ]);

        $res = $this->getJson('/api/terms/current');
        $res->assertStatus(404)
            ->assertJson([
                'success' => false,
                'code' => 'TERMS_NOT_PUBLISHED',
            ]);

        $this->assertStringNotContainsString('Secret Draft Terms', $res->getContent());
        $this->assertStringNotContainsString('Unpublished draft content', $res->getContent());

        // Also when an older version is published and a newer version is a draft,
        // public endpoint must only return the published version.
        TermsAndCondition::create([
            'version' => '0.9',
            'title' => 'Live Terms v0.9',
            'content' => '<p>Live public content.</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
            'created_by' => 'admin-1',
        ]);

        $res2 = $this->getJson('/api/terms/current');
        $res2->assertOk()
            ->assertJsonPath('data.version', '0.9')
            ->assertJsonPath('data.title', 'Live Terms v0.9');
    }

    public function test_unauthorised_users_cannot_manage_terms(): void
    {
        // Unauthenticated
        $this->getJson('/api/super-admin/terms')->assertStatus(401);
        $this->postJson('/api/super-admin/terms', [
            'version' => '1.0',
            'title' => 'Test',
            'content' => '<p>Body</p>',
        ])->assertStatus(401);

        // Authenticated regular user (non-admin)
        $regular = $this->createRegularUser();
        $token = $regular->createToken('regular')->plainTextToken;

        $this->withToken($token)->getJson('/api/super-admin/terms')->assertStatus(403);
        $this->withToken($token)->getJson('/api/super-admin/terms/current')->assertStatus(403);
        $this->withToken($token)->getJson('/api/super-admin/terms/history')->assertStatus(403);
        $this->withToken($token)->postJson('/api/super-admin/terms', [
            'version' => '1.0',
            'title' => 'Blocked',
            'content' => '<p>Blocked</p>',
        ])->assertStatus(403);
        $this->withToken($token)->putJson('/api/super-admin/terms/1', [
            'title' => 'Blocked Edit',
        ])->assertStatus(403);
        $this->withToken($token)->postJson('/api/super-admin/terms/1/publish')->assertStatus(403);
    }

    public function test_authorised_super_admin_can_create_and_edit_drafts(): void
    {
        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('superadmin')->plainTextToken;

        $createRes = $this->withToken($token)->postJson('/api/super-admin/terms', [
            'version' => '1.0',
            'title' => 'Initial Draft',
            'content' => '<h1>Terms</h1><p>Initial paragraph.</p><ul><li>Clause 1</li></ul>',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.terms.version', '1.0')
            ->assertJsonPath('data.terms.status', 'DRAFT')
            ->assertJsonPath('data.terms.published_at', null);

        $id = $createRes->json('data.terms.id');

        // Edit draft
        $updateRes = $this->withToken($token)->putJson("/api/super-admin/terms/{$id}", [
            'title' => 'Updated Draft Title',
            'content' => '<h1>Terms</h1><p>Updated paragraph with <a href="https://nubibill.com">link</a>.</p>',
        ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.terms.title', 'Updated Draft Title')
            ->assertJsonPath('data.terms.status', 'DRAFT');

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'terms_and_conditions',
            'record_id' => (string) $id,
            'action' => 'CREATE',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'terms_and_conditions',
            'record_id' => (string) $id,
            'action' => 'UPDATE',
        ]);
    }

    public function test_publishing_creates_new_version_and_preserves_history(): void
    {
        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('superadmin')->plainTextToken;

        // Create and publish v1.0
        $v1Res = $this->withToken($token)->postJson('/api/super-admin/terms', [
            'version' => '1.0',
            'title' => 'Terms v1.0',
            'content' => '<p>Version 1.0 legal terms.</p>',
        ])->assertStatus(201);
        $v1Id = $v1Res->json('data.terms.id');

        $this->withToken($token)
            ->postJson("/api/super-admin/terms/{$v1Id}/publish")
            ->assertOk()
            ->assertJsonPath('data.terms.status', 'PUBLISHED');

        // Attempting to edit published version directly must be rejected
        $this->withToken($token)
            ->putJson("/api/super-admin/terms/{$v1Id}", ['title' => 'Tampered'])
            ->assertStatus(422)
            ->assertJson(['code' => 'TERMS_IMMUTABLE']);

        // Create and publish v2.0
        $v2Res = $this->withToken($token)->postJson('/api/super-admin/terms', [
            'version' => '2.0',
            'title' => 'Terms v2.0',
            'content' => '<p>Version 2.0 updated terms.</p>',
        ])->assertStatus(201);
        $v2Id = $v2Res->json('data.terms.id');

        // Before publishing v2.0, public endpoint still returns v1.0
        $this->getJson('/api/terms/current')
            ->assertOk()
            ->assertJsonPath('data.version', '1.0');

        $this->withToken($token)
            ->postJson("/api/super-admin/terms/{$v2Id}/publish")
            ->assertOk()
            ->assertJsonPath('data.terms.status', 'PUBLISHED')
            ->assertJsonPath('data.terms.version', '2.0');

        // v1.0 is now ARCHIVED with original content preserved
        $v1 = TermsAndCondition::findOrFail($v1Id);
        $this->assertSame('ARCHIVED', $v1->status);
        $this->assertSame('<p>Version 1.0 legal terms.</p>', $v1->content);
        $this->assertNotNull($v1->published_at);

        // Public current returns v2.0
        $this->getJson('/api/terms/current')
            ->assertOk()
            ->assertJsonPath('data.version', '2.0');

        // History returns both v2.0 and v1.0
        $historyRes = $this->withToken($token)->getJson('/api/super-admin/terms/history');
        $historyRes->assertOk()->assertJsonCount(2, 'data.history');

        $this->assertGreaterThanOrEqual(2, AuditLog::where('module', 'terms_and_conditions')->where('action', 'PUBLISH')->count());
    }

    public function test_empty_terms_cannot_be_published(): void
    {
        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('superadmin')->plainTextToken;

        $draftRes = $this->withToken($token)->postJson('/api/super-admin/terms', [
            'version' => '1.0-empty',
            'title' => 'Empty Body Draft',
            'content' => '<p>   <br>  </p>',
        ])->assertStatus(201);

        $id = $draftRes->json('data.terms.id');

        $pubRes = $this->withToken($token)->postJson("/api/super-admin/terms/{$id}/publish");
        $pubRes->assertStatus(422)
            ->assertJson([
                'success' => false,
                'code' => 'EMPTY_TERMS_CONTENT',
            ]);

        $this->assertSame('DRAFT', TermsAndCondition::findOrFail($id)->status);

        // Also script-only payload that sanitizes to empty cannot be published
        $scriptDraft = $this->withToken($token)->postJson('/api/super-admin/terms', [
            'version' => '1.0-xss',
            'title' => 'XSS Draft',
            'content' => '<script>alert("xss")</script>',
        ])->assertStatus(201);

        $this->withToken($token)
            ->postJson('/api/super-admin/terms/'.$scriptDraft->json('data.terms.id').'/publish')
            ->assertStatus(422)
            ->assertJson(['code' => 'EMPTY_TERMS_CONTENT']);
    }

    public function test_registration_without_acceptance_is_rejected(): void
    {
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Terms v1.0',
            'content' => '<p>Please accept these terms.</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $res = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        $res->assertStatus(422)
            ->assertJson(['success' => false])
            ->assertJsonValidationErrors(['terms_accepted', 'terms_version']);

        $this->assertDatabaseMissing('users', ['email' => 'rahul@example.com']);
    }

    public function test_registration_with_false_acceptance_is_rejected(): void
    {
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Terms v1.0',
            'content' => '<p>Please accept these terms.</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $res = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload([
            'terms_accepted' => false,
            'terms_version' => '1.0',
        ]));

        $res->assertStatus(422)
            ->assertJson(['success' => false])
            ->assertJsonValidationErrors(['terms_accepted']);

        $this->assertDatabaseMissing('users', ['email' => 'rahul@example.com']);
    }

    public function test_registration_with_outdated_version_is_rejected(): void
    {
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Terms v1.0',
            'content' => '<p>Old terms.</p>',
            'status' => TermsAndCondition::STATUS_ARCHIVED,
            'published_at' => now()->subDay(),
        ]);
        TermsAndCondition::create([
            'version' => '2.0',
            'title' => 'Terms v2.0',
            'content' => '<p>Latest terms.</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $res = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload([
            'terms_accepted' => true,
            'terms_version' => '1.0',
        ]));

        $res->assertStatus(422)
            ->assertJson([
                'success' => false,
                'code' => 'TERMS_VERSION_OUTDATED',
                'data' => [
                    'current_version' => '2.0',
                ],
            ])
            ->assertJsonValidationErrors(['terms_version']);

        $this->assertDatabaseMissing('users', ['email' => 'rahul@example.com']);
    }

    public function test_registration_with_current_version_succeeds_and_stores_server_timestamp(): void
    {
        TermsAndCondition::create([
            'version' => '2.1',
            'title' => 'Terms v2.1',
            'content' => '<p>Current valid terms.</p>',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $clientForgedTimestamp = '2000-01-01T00:00:00Z';

        $res = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload([
            'terms_accepted' => 'true',
            'terms_version' => '2.1',
            'terms_accepted_at' => $clientForgedTimestamp, // Must be ignored
            'accepted_terms_version' => '99.9',            // Must be ignored
        ]));

        $res->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => ['email' => 'rahul@example.com'],
            ]);

        $user = User::where('email', 'rahul@example.com')->firstOrFail();
        $this->assertSame('2.1', $user->accepted_terms_version);
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNotEquals(2000, $user->terms_accepted_at->year);
        $this->assertTrue($user->terms_accepted_at->greaterThan(now()->subMinutes(5)));
    }

    public function test_registration_fails_safely_when_no_terms_are_published(): void
    {
        // Only a draft exists, nothing published
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Draft Only',
            'content' => '<p>Draft.</p>',
            'status' => TermsAndCondition::STATUS_DRAFT,
        ]);

        $res = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload([
            'terms_accepted' => true,
            'terms_version' => '1.0',
        ]));

        $res->assertStatus(422)
            ->assertJson([
                'success' => false,
                'code' => 'TERMS_NOT_PUBLISHED',
            ]);

        $this->assertDatabaseMissing('users', ['email' => 'rahul@example.com']);
    }

    public function test_html_sanitizer_strips_scripts_event_handlers_and_unsafe_links(): void
    {
        $sanitizer = new TermsHtmlSanitizer;
        $dirty = '<h1>Heading</h1><script>alert(1)</script><p onclick="evil()">Safe <strong>bold</strong> text</p>'
            .'<a href="javascript:alert(2)" onclick="hack()">Bad Link</a>'
            .'<a href="https://nubibill.com/privacy" onmouseover="steal()">Good Link</a>'
            .'<img src="x" onerror="alert(3)">';

        $clean = $sanitizer->sanitize($dirty);

        $this->assertStringContainsString('<h1>Heading</h1>', $clean);
        $this->assertStringContainsString('<strong>bold</strong>', $clean);
        $this->assertStringContainsString('https://nubibill.com/privacy', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('alert(', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('onmouseover', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('<img', $clean);
    }
}
