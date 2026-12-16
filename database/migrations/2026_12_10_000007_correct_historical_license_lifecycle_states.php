<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_license_tokens')) {
            return;
        }

        $hasLifecycleState = Schema::hasColumn('business_license_tokens', 'lifecycle_state');
        $hasSupersededBy = Schema::hasColumn('business_license_tokens', 'superseded_by_token_id');

        if (! $hasLifecycleState) {
            return;
        }

        $auditStates = [];
        if (Schema::hasTable('subscription_audit_logs')) {
            $audits = DB::table('subscription_audit_logs')
                ->where(function ($query): void {
                    $query->where('event_type', 'LICENSE_REVOKED')
                        ->orWhere('event_type', 'like', 'LICENSE_INVALIDATED%');
                })
                ->get(['event_type', 'previous_state', 'new_state']);

            foreach ($audits as $audit) {
                $licenseIds = [];
                foreach ([$audit->new_state, $audit->previous_state] as $rawJson) {
                    if (! is_string($rawJson) || $rawJson === '') {
                        continue;
                    }
                    $decoded = json_decode($rawJson, true);
                    if (! is_array($decoded) || empty($decoded['license_id'])) {
                        continue;
                    }
                    $licenseIds[(string) $decoded['license_id']] = true;
                }

                $auditState = strtoupper((string) $audit->event_type) === 'LICENSE_REVOKED'
                    ? 'REVOKED'
                    : (strtoupper((string) $audit->event_type) === 'LICENSE_INVALIDATED_ON_EXPIRY'
                        ? 'EXPIRED'
                        : 'INVALIDATED');

                foreach (array_keys($licenseIds) as $licenseId) {
                    if (! isset($auditStates[$licenseId])) {
                        $auditStates[$licenseId] = $auditState;

                        continue;
                    }
                    if ($auditStates[$licenseId] !== $auditState) {
                        $auditStates[$licenseId] = 'REVOKED';
                    }
                }
            }
        }

        $rowColumns = [
            'id',
            'business_id',
            'business_subscription_id',
            'token_version',
            'revoked_at',
            'lifecycle_state',
        ];
        if ($hasSupersededBy) {
            $rowColumns[] = 'superseded_by_token_id';
        }

        $rows = DB::table('business_license_tokens')->get($rowColumns);

        foreach ($rows as $row) {
            $licenseId = (string) $row->id;
            $explicitState = strtoupper(trim((string) ($row->lifecycle_state ?? '')));
            $hasAuditState = isset($auditStates[$licenseId]);
            $auditState = $hasAuditState ? $auditStates[$licenseId] : null;

            if ($auditState === 'REVOKED') {
                $state = 'REVOKED';
            } elseif ($hasAuditState
                && in_array($explicitState, ['REVOKED', 'INVALIDATED', 'EXPIRED'], true)
                && $explicitState !== $auditState) {
                $state = 'REVOKED';
            } elseif (in_array($explicitState, ['REVOKED', 'INVALIDATED', 'EXPIRED'], true)) {
                $state = $explicitState;
            } elseif ($auditState === 'EXPIRED') {
                $state = 'EXPIRED';
            } elseif ($auditState === 'INVALIDATED') {
                $state = 'INVALIDATED';
            } elseif ($explicitState === 'SUPERSEDED') {
                $targetId = $hasSupersededBy ? trim((string) ($row->superseded_by_token_id ?? '')) : '';
                $target = $targetId === '' ? null : DB::table('business_license_tokens')
                    ->where('id', $targetId)
                    ->where('business_id', (string) $row->business_id)
                    ->where('business_subscription_id', (string) $row->business_subscription_id)
                    ->where('lifecycle_state', 'ACTIVE')
                    ->whereNull('revoked_at')
                    ->first(['id', 'token_version']);

                $state = ($target !== null
                    && (int) $target->token_version > (int) $row->token_version)
                    ? 'SUPERSEDED'
                    : 'REVOKED';
            } elseif ($row->revoked_at !== null) {
                $state = 'REVOKED';
            } else {
                $state = 'ACTIVE';
            }

            $updates = ['lifecycle_state' => $state];
            if ($hasSupersededBy) {
                $updates['superseded_by_token_id'] = $state === 'SUPERSEDED'
                    ? ($row->superseded_by_token_id ?? null)
                    : null;
            }

            DB::table('business_license_tokens')
                ->where('id', $licenseId)
                ->update($updates);
        }
    }

    public function down(): void
    {
        // Lifecycle correction is data-only and cannot safely restore guessed historical states.
    }
};
