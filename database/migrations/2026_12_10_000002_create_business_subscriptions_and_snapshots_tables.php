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
        if (! Schema::hasTable('business_subscriptions')) {
            Schema::create('business_subscriptions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('business_id', 100);
                $table->unsignedBigInteger('plan_id')->nullable();

                // Immutable purchased plan snapshot
                $table->string('plan_code_snapshot', 64);
                $table->string('plan_name_snapshot', 120);
                $table->string('plan_visibility_snapshot', 20);
                $table->string('target_business_id_snapshot', 100)->nullable();
                $table->unsignedInteger('plan_version_snapshot')->default(1);
                $table->unsignedBigInteger('price_paise_snapshot');
                $table->string('currency_snapshot', 3)->default('INR');
                $table->unsignedInteger('duration_seconds_snapshot');
                $table->dateTime('snapshot_locked_at');

                // Lifecycle, active-slot enforcement, and immutable queue sequence
                $table->string('status', 32);
                $table->string('active_business_id', 100)->nullable();
                $table->unsignedBigInteger('queue_sequence');
                $table->dateTime('purchased_at');
                $table->dateTime('activated_at')->nullable();
                $table->dateTime('starts_at')->nullable();
                $table->dateTime('expires_at')->nullable();
                $table->dateTime('terminated_at')->nullable();
                $table->dateTime('expired_at')->nullable();

                // Private-plan pause/resume tracking (D1)
                $table->dateTime('paused_at')->nullable();
                $table->dateTime('resumed_at')->nullable();
                $table->unsignedInteger('remaining_seconds_at_pause')->nullable();
                $table->uuid('paused_by_subscription_id')->nullable();

                // Administrative cancellation metadata (D4)
                $table->dateTime('cancelled_at')->nullable();
                $table->string('cancellation_reason', 255)->nullable();

                // Actor & switching audit fields
                $table->string('selected_by_actor_type', 24)->nullable();
                $table->string('selected_by_actor_id', 64)->nullable();
                $table->string('switch_reason', 255)->nullable();
                $table->uuid('terminated_by_subscription_id')->nullable();

                // Source channel & concurrency/idempotency controls (D2)
                $table->string('source_channel', 32)->default('ONLINE_CUSTOMER');
                $table->string('idempotency_key', 100)->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();

                $table->unique('active_business_id', 'bs_active_biz_unique');
                $table->unique(['business_id', 'queue_sequence'], 'bs_biz_queue_unique');
                $table->unique(['business_id', 'idempotency_key'], 'bs_biz_idem_unique');
                $table->index(['business_id', 'status', 'queue_sequence'], 'bs_biz_status_q_idx');
                $table->index(['business_id', 'expires_at'], 'bs_biz_exp_idx');
                $table->index('plan_id', 'bs_plan_idx');
                $table->index('paused_by_subscription_id', 'bs_paused_by_idx');
                $table->index('terminated_by_subscription_id', 'bs_term_by_idx');

                $table->foreign('business_id', 'bs_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
                $table->foreign('active_business_id', 'bs_active_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
                $table->foreign('plan_id', 'bs_plan_fk')
                    ->references('id')
                    ->on('plans')
                    ->restrictOnDelete();
                $table->foreign('paused_by_subscription_id', 'bs_paused_by_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
                $table->foreign('terminated_by_subscription_id', 'bs_term_by_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('business_subscription_features')) {
            Schema::create('business_subscription_features', function (Blueprint $table): void {
                $table->id();
                $table->uuid('business_subscription_id');
                $table->string('feature_key', 100);
                $table->boolean('is_enabled');
                $table->dateTime('created_at');

                $table->unique(['business_subscription_id', 'feature_key'], 'bsf_sub_feat_unique');
                $table->index('feature_key', 'bsf_feature_key_idx');
                $table->foreign('business_subscription_id', 'bsf_sub_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('business_subscription_limits')) {
            Schema::create('business_subscription_limits', function (Blueprint $table): void {
                $table->id();
                $table->uuid('business_subscription_id');
                $table->string('limit_key', 100);
                $table->bigInteger('limit_value')->nullable();
                $table->string('limit_period', 24)->nullable();
                $table->dateTime('created_at');

                $table->unique(['business_subscription_id', 'limit_key'], 'bsl_sub_limit_unique');
                $table->index('limit_key', 'bsl_limit_key_idx');
                $table->foreign('business_subscription_id', 'bsl_sub_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_subscription_limits');
        Schema::dropIfExists('business_subscription_features');
        Schema::dropIfExists('business_subscriptions');
    }
};
