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
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'created_by')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('created_by', 64)->nullable()->after('activated_by')->index();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'created_by')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex(['created_by']);
                $table->dropColumn('created_by');
            });
        }
    }
};
