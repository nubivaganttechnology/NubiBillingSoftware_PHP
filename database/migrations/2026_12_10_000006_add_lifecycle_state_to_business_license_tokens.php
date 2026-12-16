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
        if (Schema::hasTable('business_license_tokens')) {
            Schema::table('business_license_tokens', function (Blueprint $table): void {
                if (! Schema::hasColumn('business_license_tokens', 'lifecycle_state')) {
                    $table->string('lifecycle_state', 24)->default('ACTIVE')->after('idempotency_key');
                }
                if (! Schema::hasColumn('business_license_tokens', 'superseded_by_token_id')) {
                    $table->uuid('superseded_by_token_id')->nullable()->after('lifecycle_state');
                }
            });

            Schema::table('business_license_tokens', function (Blueprint $table): void {
                $indexes = collect(Schema::getIndexes('business_license_tokens'))->pluck('name')->all();
                if (! in_array('blt_biz_state_idx', $indexes, true)) {
                    $table->index(['business_id', 'lifecycle_state'], 'blt_biz_state_idx');
                }
            });

            // Fail-closed one-time backfill for historical tokens:
            // unrevoked tokens become ACTIVE; tokens explicitly revoked or invalidated become
            // REVOKED/INVALIDATED/EXPIRED; only clean supersessions without prior invalidation become SUPERSEDED.
            $revokedIds = [];
            if (Schema::hasTable('subscription_audit_logs')) {
                $audits = DB::table('subscription_audit_logs')
                    ->where(function ($q): void {
                        $q->where('event_type', 'LICENSE_REVOKED')
                            ->orWhere('event_type', 'like', 'LICENSE_INVALIDATED%');
                    })
                    ->get(['previous_state', 'new_state']);

                foreach ($audits as $audit) {
                    foreach ([$audit->new_state, $audit->previous_state] as $rawJson) {
                        if (! is_string($rawJson) || $rawJson === '') {
                            continue;
                        }
                        $decoded = json_decode($rawJson, true);
                        if (is_array($decoded) && ! empty($decoded['license_id'])) {
                            $revokedIds[(string) $decoded['license_id']] = true;
                        }
                    }
                }
            }

            $rows = DB::table('business_license_tokens')
                ->get(['id', 'revoked_at', 'revocation_reason']);

            foreach ($rows as $row) {
                if ($row->revoked_at === null) {
                    $state = 'ACTIVE';
                } elseif (
                    is_string($row->revocation_reason)
                    && str_starts_with($row->revocation_reason, 'Superseded by token_version ')
                    && ! isset($revokedIds[(string) $row->id])
                ) {
                    $state = 'SUPERSEDED';
                } else {
                    $state = 'REVOKED';
                }

                DB::table('business_license_tokens')
                    ->where('id', $row->id)
                    ->update(['lifecycle_state' => $state]);
            }
        }

        if (Schema::hasTable('license_signing_keys')) {
            Schema::table('license_signing_keys', function (Blueprint $table): void {
                if (! Schema::hasColumn('license_signing_keys', 'revoked_at')) {
                    $table->dateTime('revoked_at')->nullable()->after('retired_at');
                }
                if (! Schema::hasColumn('license_signing_keys', 'revocation_reason')) {
                    $table->string('revocation_reason', 255)->nullable()->after('revoked_at');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('license_signing_keys')) {
            Schema::table('license_signing_keys', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    Schema::hasColumn('license_signing_keys', 'revocation_reason') ? 'revocation_reason' : null,
                    Schema::hasColumn('license_signing_keys', 'revoked_at') ? 'revoked_at' : null,
                ]));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('business_license_tokens')) {
            Schema::table('business_license_tokens', function (Blueprint $table): void {
                $indexes = collect(Schema::getIndexes('business_license_tokens'))->pluck('name')->all();
                if (in_array('blt_biz_state_idx', $indexes, true)) {
                    $table->dropIndex('blt_biz_state_idx');
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('business_license_tokens', 'superseded_by_token_id') ? 'superseded_by_token_id' : null,
                    Schema::hasColumn('business_license_tokens', 'lifecycle_state') ? 'lifecycle_state' : null,
                ]));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
