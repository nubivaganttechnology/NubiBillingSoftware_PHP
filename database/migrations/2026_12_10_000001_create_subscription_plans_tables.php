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
        if (! Schema::hasTable('plans')) {
            Schema::create('plans', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 64);
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->string('visibility', 20)->default('PUBLIC');
                $table->string('target_business_id', 100)->nullable();
                $table->unsignedBigInteger('price_paise');
                $table->string('currency', 3)->default('INR');
                $table->unsignedInteger('duration_seconds');
                $table->unsignedInteger('plan_version')->default(1);
                $table->boolean('requires_payment_verification')->default(true);
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->string('created_by', 64)->nullable();
                $table->string('updated_by', 64)->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique('code', 'plans_code_unique');
                $table->index(['visibility', 'is_active', 'target_business_id'], 'plans_vis_act_biz_idx');
                $table->index('target_business_id', 'plans_target_biz_idx');
                $table->foreign('target_business_id', 'plans_target_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('plan_features')) {
            Schema::create('plan_features', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('plan_id');
                $table->string('feature_key', 100);
                $table->boolean('is_enabled')->default(true);
                $table->timestamps();

                $table->unique(['plan_id', 'feature_key'], 'pf_plan_feat_unique');
                $table->index('feature_key', 'pf_feature_key_idx');
                $table->foreign('plan_id', 'pf_plan_fk')
                    ->references('id')
                    ->on('plans')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('plan_limits')) {
            Schema::create('plan_limits', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('plan_id');
                $table->string('limit_key', 100);
                $table->bigInteger('limit_value')->nullable();
                $table->string('limit_period', 24)->nullable();
                $table->timestamps();

                $table->unique(['plan_id', 'limit_key'], 'pl_plan_limit_unique');
                $table->index('limit_key', 'pl_limit_key_idx');
                $table->foreign('plan_id', 'pl_plan_fk')
                    ->references('id')
                    ->on('plans')
                    ->restrictOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_limits');
        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('plans');
    }
};
