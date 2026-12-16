<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plans')) {
            Schema::table('plans', function (Blueprint $table): void {
                if (! Schema::hasColumn('plans', 'entitlement_mode')) {
                    $table->string('entitlement_mode', 24)->default('DURATION')->after('visibility');
                }
            });

            if (! $this->hasIndex('plans', 'plans_vis_mode_act_biz_idx')) {
                Schema::table('plans', function (Blueprint $table): void {
                    $table->index(['visibility', 'entitlement_mode', 'is_active', 'target_business_id'], 'plans_vis_mode_act_biz_idx');
                });
            }
        }

        if (Schema::hasTable('business_subscriptions') && ! Schema::hasColumn('business_subscriptions', 'entitlement_mode_snapshot')) {
            Schema::table('business_subscriptions', function (Blueprint $table): void {
                $table->string('entitlement_mode_snapshot', 24)->default('DURATION')->after('plan_visibility_snapshot');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('business_subscriptions') && Schema::hasColumn('business_subscriptions', 'entitlement_mode_snapshot')) {
            Schema::table('business_subscriptions', function (Blueprint $table): void {
                $table->dropColumn('entitlement_mode_snapshot');
            });
        }

        if (Schema::hasTable('plans')) {
            if ($this->hasIndex('plans', 'plans_vis_mode_act_biz_idx')) {
                Schema::table('plans', function (Blueprint $table): void {
                    $table->dropIndex('plans_vis_mode_act_biz_idx');
                });
            }
            if (Schema::hasColumn('plans', 'entitlement_mode')) {
                Schema::table('plans', function (Blueprint $table): void {
                    $table->dropColumn('entitlement_mode');
                });
            }
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $indexName) {
                return true;
            }
        }

        return false;
    }
};
