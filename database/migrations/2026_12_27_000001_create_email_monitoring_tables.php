<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('email_mailboxes')) {
            Schema::create('email_mailboxes', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('key', 32)->unique('emb_key_unique');
                $table->string('address', 255)->nullable();
                $table->boolean('sent_archive_enabled')->default(false);
                $table->boolean('bounce_monitor_enabled')->default(true);
                $table->boolean('auto_retry_enabled')->default(false);
                $table->boolean('persist_body_enabled')->default(false);
                $table->string('inbox_folder', 100)->default('INBOX');
                $table->unsignedBigInteger('inbox_uid_validity')->nullable();
                $table->unsignedBigInteger('inbox_last_uid')->default(0);
                $table->string('sent_folder', 100)->default('Sent');
                $table->unsignedBigInteger('sent_uid_validity')->nullable();
                $table->unsignedBigInteger('sent_last_uid')->default(0);
                $table->dateTime('last_sync_started_at')->nullable();
                $table->dateTime('last_sync_completed_at')->nullable();
                $table->string('last_sync_status', 32)->nullable();
                $table->string('last_sync_error', 500)->nullable();
                $table->unsignedSmallInteger('consecutive_sync_failures')->default(0);
                $table->string('health_status', 32)->default('NOT_CHECKED');
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('email_messages')) {
            Schema::create('email_messages', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('tracking_id', 64)->unique('em_tracking_id_unique');
                $table->string('message_id', 255)->nullable()->index('em_message_id_idx');
                $table->string('mailbox_key', 32)->index('em_mailbox_key_idx');
                $table->string('category', 64)->index('em_category_idx');
                $table->string('mailable_class', 255);
                $table->string('subject', 255);
                $table->string('from_address', 255);
                $table->string('from_name', 255)->nullable();
                $table->string('idempotency_key', 191)->nullable()->unique('em_idempotency_unique');
                $table->string('business_id', 100)->nullable()->index('em_business_id_idx');
                $table->string('user_id', 100)->nullable()->index('em_user_id_idx');
                $table->string('related_type', 100)->nullable();
                $table->string('related_id', 100)->nullable();
                $table->boolean('contains_sensitive_secret')->default(false);
                $table->string('smtp_status', 32)->default('PENDING')->index('em_smtp_status_idx');
                $table->string('overall_delivery_status', 32)->default('PENDING')->index('em_delivery_status_idx');
                $table->string('archive_status', 32)->default('NOT_APPLICABLE')->index('em_archive_status_idx');
                $table->unsignedSmallInteger('attempt_count')->default(0);
                $table->unsignedSmallInteger('max_attempts')->default(3);
                $table->boolean('is_retry_eligible')->default(false);
                $table->dateTime('next_retry_at')->nullable();
                $table->string('smtp_response_code', 16)->nullable();
                $table->string('smtp_enhanced_code', 16)->nullable();
                $table->string('last_error_summary', 500)->nullable();
                $table->longText('payload_encrypted')->nullable();
                $table->string('archive_spool_path', 255)->nullable();
                $table->unsignedSmallInteger('archive_attempt_count')->default(0);
                $table->dateTime('archive_next_retry_at')->nullable();
                $table->dateTime('archived_at')->nullable();
                $table->unsignedBigInteger('archived_imap_uid')->nullable();
                $table->unsignedBigInteger('archived_uid_validity')->nullable();
                $table->string('archive_last_error', 500)->nullable();
                $table->dateTime('smtp_submitted_at')->nullable();
                $table->dateTime('smtp_accepted_at')->nullable();
                $table->dateTime('last_event_at')->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();

                $table->index(['related_type', 'related_id'], 'em_related_idx');
                $table->index(['mailbox_key', 'smtp_status', 'created_at'], 'em_mb_smtp_created_idx');
                $table->index(['overall_delivery_status', 'created_at'], 'em_delivery_created_idx');
                $table->index(['archive_status', 'archive_next_retry_at'], 'em_arch_retry_idx');
                $table->index(['is_retry_eligible', 'next_retry_at'], 'em_retry_due_idx');
            });
        }

        if (! Schema::hasTable('email_recipients')) {
            Schema::create('email_recipients', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('email_message_id');
                $table->string('recipient_type', 8)->default('TO');
                $table->string('email', 255)->index('er_email_idx');
                $table->char('email_sha256', 64)->index('er_email_sha256_idx');
                $table->string('display_name', 255)->nullable();
                $table->string('delivery_status', 32)->default('PENDING')->index('er_delivery_status_idx');
                $table->string('dsn_action', 32)->nullable();
                $table->string('dsn_status_code', 16)->nullable();
                $table->string('remote_mta', 255)->nullable();
                $table->string('diagnostic_code', 500)->nullable();
                $table->dateTime('bounced_at')->nullable();
                $table->dateTime('delivered_at')->nullable();
                $table->dateTime('last_event_at')->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();

                $table->foreign('email_message_id', 'er_email_message_fk')
                    ->references('id')
                    ->on('email_messages')
                    ->cascadeOnDelete();

                $table->unique(['email_message_id', 'recipient_type', 'email_sha256'], 'er_msg_type_sha_unique');
            });
        }

        if (! Schema::hasTable('email_delivery_events')) {
            Schema::create('email_delivery_events', function (Blueprint $table): void {
                $table->id();
                $table->uuid('event_uuid')->unique('ede_event_uuid_unique');
                $table->uuid('email_message_id')->nullable()->index('ede_email_message_id_idx');
                $table->uuid('email_recipient_id')->nullable()->index('ede_email_recipient_id_idx');
                $table->string('mailbox_key', 32)->nullable()->index('ede_mailbox_key_idx');
                $table->string('source', 32);
                $table->string('event_type', 48)->index('ede_event_type_idx');
                $table->string('status_code', 16)->nullable();
                $table->string('enhanced_code', 16)->nullable();
                $table->string('summary', 500);
                $table->json('metadata')->nullable();
                $table->unsignedBigInteger('imap_uid_validity')->nullable();
                $table->unsignedBigInteger('imap_uid')->nullable();
                $table->char('idempotency_hash', 64)->unique('ede_idempotency_hash_unique');
                $table->dateTime('occurred_at');
                $table->dateTime('created_at');

                $table->index(['email_message_id', 'occurred_at'], 'ede_msg_occurred_idx');
                $table->index(['event_type', 'occurred_at'], 'ede_type_occurred_idx');
            });
        }

        if (! Schema::hasTable('email_imap_processed_messages')) {
            Schema::create('email_imap_processed_messages', function (Blueprint $table): void {
                $table->id();
                $table->string('mailbox_key', 32);
                $table->string('folder', 100);
                $table->unsignedBigInteger('uid_validity');
                $table->unsignedBigInteger('uid');
                $table->string('inbound_message_id', 255)->nullable();
                $table->char('content_sha256', 64);
                $table->string('classification', 32);
                $table->string('correlation_status', 32);
                $table->uuid('matched_email_message_id')->nullable()->index('eimp_matched_msg_idx');
                $table->dateTime('processed_at');

                $table->unique(['mailbox_key', 'folder', 'uid_validity', 'uid'], 'eimp_mailbox_folder_uid_unique');
                $table->index(['classification', 'correlation_status'], 'eimp_class_corr_idx');
            });
        }

        if (! Schema::hasTable('email_audit_logs')) {
            Schema::create('email_audit_logs', function (Blueprint $table): void {
                $table->id();
                $table->uuid('event_uuid')->unique('eal_event_uuid_unique');
                $table->uuid('actor_user_id')->nullable()->index('eal_actor_user_id_idx');
                $table->string('actor_role', 32)->nullable();
                $table->string('action', 64)->index('eal_action_idx');
                $table->string('target_type', 64)->nullable();
                $table->string('target_id', 100)->nullable();
                $table->string('reason', 500)->nullable();
                $table->json('context')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->dateTime('created_at');

                $table->index(['target_type', 'target_id'], 'eal_target_idx');
            });
        }

        // Seed default mailbox policy rows (no credentials stored in DB)
        if (Schema::hasTable('email_mailboxes')) {
            $nowUtc = now('UTC')->format('Y-m-d H:i:s');
            $defaults = [
                [
                    'key' => 'info',
                    'address' => config('mail.monitoring.mailboxes.info.address') ?: config('mail.mailers.info.from.address'),
                    'sent_archive_enabled' => true,
                    'bounce_monitor_enabled' => true,
                    'auto_retry_enabled' => false,
                    'persist_body_enabled' => false,
                    'inbox_folder' => (string) config('mail.monitoring.mailboxes.info.inbox_folder', 'INBOX'),
                    'sent_folder' => (string) config('mail.monitoring.mailboxes.info.sent_folder', 'Sent'),
                ],
                [
                    'key' => 'support',
                    'address' => config('mail.monitoring.mailboxes.support.address') ?: config('mail.mailers.support.from.address'),
                    'sent_archive_enabled' => true,
                    'bounce_monitor_enabled' => true,
                    'auto_retry_enabled' => false,
                    'persist_body_enabled' => false,
                    'inbox_folder' => (string) config('mail.monitoring.mailboxes.support.inbox_folder', 'INBOX'),
                    'sent_folder' => (string) config('mail.monitoring.mailboxes.support.sent_folder', 'Sent'),
                ],
                [
                    'key' => 'noreply',
                    'address' => config('mail.monitoring.mailboxes.noreply.address') ?: config('mail.mailers.noreply.from.address'),
                    'sent_archive_enabled' => false,
                    'bounce_monitor_enabled' => true,
                    'auto_retry_enabled' => false,
                    'persist_body_enabled' => false,
                    'inbox_folder' => (string) config('mail.monitoring.mailboxes.noreply.inbox_folder', 'INBOX'),
                    'sent_folder' => (string) config('mail.monitoring.mailboxes.noreply.sent_folder', 'Sent'),
                ],
            ];

            foreach ($defaults as $mailbox) {
                if (! DB::table('email_mailboxes')->where('key', $mailbox['key'])->exists()) {
                    DB::table('email_mailboxes')->insert([
                        ...$mailbox,
                        'id' => (string) Str::uuid(),
                        'health_status' => 'NOT_CHECKED',
                        'consecutive_sync_failures' => 0,
                        'inbox_last_uid' => 0,
                        'sent_last_uid' => 0,
                        'created_at' => $nowUtc,
                        'updated_at' => $nowUtc,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('email_audit_logs');
        Schema::dropIfExists('email_imap_processed_messages');
        Schema::dropIfExists('email_delivery_events');
        Schema::dropIfExists('email_recipients');
        Schema::dropIfExists('email_messages');
        Schema::dropIfExists('email_mailboxes');
    }
};
