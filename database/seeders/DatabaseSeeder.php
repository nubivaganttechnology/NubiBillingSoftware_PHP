<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's master and system configuration data.
     *
     * Administrator / super-user accounts are never auto-created or reset
     * during database seeding and no default credentials exist here.
     */
    public function run(): void
    {
        // Seed default system app_config non-destructively (preserve existing operator settings).
        if (Schema::hasTable('app_config')) {
            DB::table('app_config')->insertOrIgnore([
                'id' => 'system',
                'document_path' => 'app_config/system',
                'is_active' => true,
                'status' => 'active',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
                'payload' => json_encode([
                    '_documentId' => 'system',
                    '_documentPath' => 'app_config/system',
                    'fields' => [
                        'isActive' => true,
                        'status' => 'active',
                        'maintenanceMessage' => null,
                    ],
                ]),
            ]);
        }

        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            $this->call(RoleAndPermissionSeeder::class);
        }

        if (Schema::hasTable('return_reasons')) {
            $this->call(ReturnReasonSeeder::class);
        }
    }
}
