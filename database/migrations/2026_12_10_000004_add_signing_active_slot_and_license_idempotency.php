<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('license_signing_keys') && ! Schema::hasColumn('license_signing_keys', 'active_slot')) {
            Schema::table('license_signing_keys', function (Blueprint $table): void {
                $table->string('active_slot', 16)->nullable()->after('status');
                $table->unique('active_slot', 'lsk_active_slot_unique');
            });

            DB::table('license_signing_keys')
                ->where('status', 'ACTIVE')
                ->update(['active_slot' => 'ACTIVE']);
        }

        if (Schema::hasTable('business_license_tokens') && ! Schema::hasColumn('business_license_tokens', 'idempotency_key')) {
            Schema::table('business_license_tokens', function (Blueprint $table): void {
                $table->string('idempotency_key', 100)->nullable()->after('revocation_reason');
                $table->unique(['business_id', 'idempotency_key'], 'blt_biz_idem_unique');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('business_license_tokens') && Schema::hasColumn('business_license_tokens', 'idempotency_key')) {
            Schema::table('business_license_tokens', function (Blueprint $table): void {
                $table->dropUnique('blt_biz_idem_unique');
                $table->dropColumn('idempotency_key');
            });
        }

        if (Schema::hasTable('license_signing_keys') && Schema::hasColumn('license_signing_keys', 'active_slot')) {
            Schema::table('license_signing_keys', function (Blueprint $table): void {
                $table->dropUnique('lsk_active_slot_unique');
                $table->dropColumn('active_slot');
            });
        }
    }
};
