<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('terms_and_conditions')) {
            Schema::create('terms_and_conditions', function (Blueprint $table): void {
                $table->id();
                $table->string('version', 50)->unique();
                $table->string('title', 255);
                $table->longText('content');
                $table->string('status', 20)->default('DRAFT')->index();
                $table->timestamp('published_at')->nullable()->index();
                $table->string('created_by', 64)->nullable();
                $table->string('updated_by', 64)->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                if (! Schema::hasColumn('users', 'accepted_terms_version')) {
                    $table->string('accepted_terms_version', 50)->nullable()->after('activated_by');
                }
                if (! Schema::hasColumn('users', 'terms_accepted_at')) {
                    $table->timestamp('terms_accepted_at')->nullable()->after('accepted_terms_version');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                $columnsToDrop = [];
                if (Schema::hasColumn('users', 'terms_accepted_at')) {
                    $columnsToDrop[] = 'terms_accepted_at';
                }
                if (Schema::hasColumn('users', 'accepted_terms_version')) {
                    $columnsToDrop[] = 'accepted_terms_version';
                }
                if ($columnsToDrop !== []) {
                    $table->dropColumn($columnsToDrop);
                }
            });
        }

        Schema::dropIfExists('terms_and_conditions');
    }
};
