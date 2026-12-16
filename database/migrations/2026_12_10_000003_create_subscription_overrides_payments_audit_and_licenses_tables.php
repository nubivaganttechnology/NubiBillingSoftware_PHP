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
        if (! Schema::hasTable('business_feature_entitlements')) {
            Schema::create('business_feature_entitlements', function (Blueprint $table): void {
                $table->id();
                $table->string('business_id', 100);
                $table->string('feature_key', 100);
                $table->boolean('is_enabled');
                $table->string('override_reason', 255);
                $table->dateTime('expires_at')->nullable();
                $table->string('updated_by', 64);
                $table->timestamps();

                $table->unique(['business_id', 'feature_key'], 'bfe_biz_feat_unique');
                $table->index('expires_at', 'bfe_exp_idx');
                $table->foreign('business_id', 'bfe_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('business_limit_overrides')) {
            Schema::create('business_limit_overrides', function (Blueprint $table): void {
                $table->id();
                $table->string('business_id', 100);
                $table->string('limit_key', 100);
                $table->bigInteger('limit_value')->nullable();
                $table->string('limit_period', 24)->nullable();
                $table->string('override_reason', 255);
                $table->dateTime('expires_at')->nullable();
                $table->string('updated_by', 64);
                $table->timestamps();

                $table->unique(['business_id', 'limit_key'], 'blo_biz_limit_unique');
                $table->index('expires_at', 'blo_exp_idx');
                $table->foreign('business_id', 'blo_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('subscription_payments')) {
            Schema::create('subscription_payments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('business_id', 100);
                $table->unsignedBigInteger('plan_id')->nullable();
                $table->uuid('business_subscription_id')->nullable();
                $table->string('payment_type', 32);
                $table->unsignedBigInteger('amount_paise');
                $table->string('currency', 3)->default('INR');
                $table->string('gateway_provider', 50)->nullable();
                $table->string('payment_reference', 120)->nullable();
                $table->string('idempotency_key', 100)->nullable();
                $table->string('status', 32);
                $table->string('failure_reason', 255)->nullable();
                $table->string('verified_by', 64)->nullable();
                $table->dateTime('verified_at')->nullable();
                $table->dateTime('paid_at')->nullable();
                $table->dateTime('refunded_at')->nullable();
                $table->string('refund_reference', 120)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['business_id', 'idempotency_key'], 'sp_biz_idem_unique');
                $table->index(['business_id', 'status'], 'sp_biz_status_idx');
                $table->index('payment_reference', 'sp_ref_idx');
                $table->index('plan_id', 'sp_plan_idx');
                $table->index('business_subscription_id', 'sp_sub_idx');

                $table->foreign('business_id', 'sp_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
                $table->foreign('plan_id', 'sp_plan_fk')
                    ->references('id')
                    ->on('plans')
                    ->restrictOnDelete();
                $table->foreign('business_subscription_id', 'sp_sub_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('subscription_payment_events')) {
            Schema::create('subscription_payment_events', function (Blueprint $table): void {
                $table->id();
                $table->uuid('event_uuid');
                $table->uuid('payment_id');
                $table->string('business_id', 100);
                $table->string('from_status', 32)->nullable();
                $table->string('to_status', 32);
                $table->string('actor_type', 24);
                $table->string('actor_id', 64)->nullable();
                $table->string('external_reference', 120)->nullable();
                $table->string('reason', 255)->nullable();
                $table->json('payload')->nullable();
                $table->dateTime('occurred_at');
                $table->dateTime('created_at');

                $table->unique('event_uuid', 'spe_event_uuid_unique');
                $table->index(['payment_id', 'occurred_at'], 'spe_pay_occ_idx');
                $table->index('business_id', 'spe_biz_idx');
                $table->index('to_status', 'spe_to_status_idx');

                $table->foreign('payment_id', 'spe_pay_fk')
                    ->references('id')
                    ->on('subscription_payments')
                    ->restrictOnDelete();
                $table->foreign('business_id', 'spe_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('subscription_audit_logs')) {
            Schema::create('subscription_audit_logs', function (Blueprint $table): void {
                $table->id();
                $table->uuid('event_uuid');
                $table->string('business_id', 100);
                $table->uuid('business_subscription_id')->nullable();
                $table->uuid('related_subscription_id')->nullable();
                $table->uuid('payment_id')->nullable();
                $table->string('event_type', 64);
                $table->string('actor_type', 24);
                $table->string('actor_id', 64)->nullable();
                $table->string('reason', 255)->nullable();
                $table->json('previous_state')->nullable();
                $table->json('new_state')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->dateTime('created_at');

                $table->unique('event_uuid', 'sal_event_uuid_unique');
                $table->index(['business_id', 'created_at'], 'sal_biz_created_idx');
                $table->index('event_type', 'sal_event_idx');
                $table->index('business_subscription_id', 'sal_sub_idx');
                $table->index('related_subscription_id', 'sal_rel_sub_idx');
                $table->index('payment_id', 'sal_pay_idx');
                $table->index('actor_id', 'sal_actor_idx');

                $table->foreign('business_id', 'sal_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
                $table->foreign('business_subscription_id', 'sal_sub_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
                $table->foreign('related_subscription_id', 'sal_rel_sub_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
                $table->foreign('payment_id', 'sal_pay_fk')
                    ->references('id')
                    ->on('subscription_payments')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('license_signing_keys')) {
            Schema::create('license_signing_keys', function (Blueprint $table): void {
                $table->id();
                $table->string('key_id', 64);
                $table->string('algorithm', 24)->default('Ed25519');
                $table->text('public_key_base64');
                $table->string('status', 24)->default('ACTIVE');
                $table->dateTime('activated_at');
                $table->dateTime('retired_at')->nullable();
                $table->dateTime('created_at');

                $table->unique('key_id', 'lsk_key_id_unique');
                $table->index('status', 'lsk_status_idx');
            });
        }

        if (! Schema::hasTable('business_license_tokens')) {
            Schema::create('business_license_tokens', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('business_id', 100);
                $table->uuid('business_subscription_id')->nullable();
                $table->unsignedBigInteger('token_version');
                $table->string('key_id', 64);
                $table->string('algorithm', 24)->default('Ed25519');
                $table->longText('signed_payload');
                $table->string('payload_sha256', 64);
                $table->text('signature_base64');
                $table->dateTime('issued_at');
                $table->dateTime('subscription_expires_at')->nullable();
                $table->dateTime('offline_valid_until')->nullable();
                $table->unsignedInteger('verification_ttl_seconds')->nullable();
                $table->dateTime('revoked_at')->nullable();
                $table->string('revoked_by', 64)->nullable();
                $table->string('revocation_reason', 255)->nullable();
                $table->dateTime('created_at');

                $table->unique(['business_id', 'token_version'], 'blt_biz_ver_unique');
                $table->index('revoked_at', 'blt_revoked_idx');
                $table->index('business_subscription_id', 'blt_sub_idx');
                $table->index('key_id', 'blt_key_idx');

                $table->foreign('business_id', 'blt_biz_fk')
                    ->references('id')
                    ->on('businesses')
                    ->restrictOnDelete();
                $table->foreign('business_subscription_id', 'blt_sub_fk')
                    ->references('id')
                    ->on('business_subscriptions')
                    ->restrictOnDelete();
                $table->foreign('key_id', 'blt_key_fk')
                    ->references('key_id')
                    ->on('license_signing_keys')
                    ->restrictOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_license_tokens');
        Schema::dropIfExists('license_signing_keys');
        Schema::dropIfExists('subscription_audit_logs');
        Schema::dropIfExists('subscription_payment_events');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('business_limit_overrides');
        Schema::dropIfExists('business_feature_entitlements');
    }
};
