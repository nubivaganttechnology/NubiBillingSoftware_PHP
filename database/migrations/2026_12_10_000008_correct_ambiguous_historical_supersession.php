<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_license_tokens')
            || ! Schema::hasColumn('business_license_tokens', 'lifecycle_state')) {
            return;
        }

        $hasSupersededBy = Schema::hasColumn('business_license_tokens', 'superseded_by_token_id');

        $terminalStates = [];
        $supersessionEvidence = [];

        $audits = Schema::hasTable('subscription_audit_logs')
            ? DB::table('subscription_audit_logs')
                ->where(function ($query): void {
                    $query->where('event_type', 'LICENSE_REVOKED')
                        ->orWhere('event_type', 'like', 'LICENSE_INVALIDATED%')
                        ->orWhere('event_type', 'LICENSE_SUPERSEDED');
                })
                ->get([
                    'event_type',
                    'business_id',
                    'business_subscription_id',
                    'previous_state',
                    'new_state',
                ])
            : collect();

        foreach ($audits as $audit) {
            $eventType = strtoupper((string) $audit->event_type);

            if ($eventType === 'LICENSE_SUPERSEDED') {
                $previous = is_string($audit->previous_state)
                    ? json_decode($audit->previous_state, true)
                    : $audit->previous_state;
                $new = is_string($audit->new_state)
                    ? json_decode($audit->new_state, true)
                    : $audit->new_state;

                if (! is_array($previous) || ! is_array($new)) {
                    continue;
                }

                $oldLicenseId = (string) ($previous['old_license_id'] ?? '');
                $replacementLicenseId = (string) ($new['replacement_license_id'] ?? '');
                $oldTokenVersion = $previous['old_token_version'] ?? null;
                $replacementTokenVersion = $new['replacement_token_version'] ?? null;

                if ($oldLicenseId === ''
                    || $replacementLicenseId === ''
                    || ! is_int($oldTokenVersion)
                    || ! is_int($replacementTokenVersion)
                    || $replacementTokenVersion <= $oldTokenVersion) {
                    continue;
                }

                $oldToken = DB::table('business_license_tokens')
                    ->where('id', $oldLicenseId)
                    ->where('business_id', (string) $audit->business_id)
                    ->where('business_subscription_id', (string) $audit->business_subscription_id)
                    ->where('token_version', $oldTokenVersion)
                    ->first(['id', 'business_id', 'business_subscription_id', 'token_version', 'lifecycle_state', 'revoked_at']);

                $replacementToken = DB::table('business_license_tokens')
                    ->where('id', $replacementLicenseId)
                    ->where('business_id', (string) $audit->business_id)
                    ->where('business_subscription_id', (string) $audit->business_subscription_id)
                    ->where('token_version', $replacementTokenVersion)
                    ->where('lifecycle_state', 'ACTIVE')
                    ->whereNull('revoked_at')
                    ->first(['id', 'business_id', 'business_subscription_id', 'token_version']);

                if (! $oldToken
                    || ! $replacementToken
                    || ! $hasSupersededBy
                    || $oldToken->revoked_at === null
                    || strtoupper((string) $oldToken->lifecycle_state) !== 'SUPERSEDED') {
                    continue;
                }

                $claim = [
                    'replacement_license_id' => $replacementLicenseId,
                    'old_token_version' => $oldTokenVersion,
                    'replacement_token_version' => $replacementTokenVersion,
                ];

                if (! isset($supersessionEvidence[$oldLicenseId])) {
                    $supersessionEvidence[$oldLicenseId] = $claim;
                } elseif ($supersessionEvidence[$oldLicenseId] !== $claim) {
                    $supersessionEvidence[$oldLicenseId] = [
                        'conflicting' => true,
                    ];
                }

                continue;
            }

            $auditState = $eventType === 'LICENSE_REVOKED'
                ? 'REVOKED'
                : ($eventType === 'LICENSE_INVALIDATED_ON_EXPIRY' ? 'EXPIRED' : 'INVALIDATED');

            foreach ([$audit->new_state, $audit->previous_state] as $rawJson) {
                if (! is_string($rawJson) || $rawJson === '') {
                    continue;
                }

                $decoded = json_decode($rawJson, true);
                if (! is_array($decoded) || empty($decoded['license_id'])) {
                    continue;
                }

                $licenseId = (string) $decoded['license_id'];
                if (! isset($terminalStates[$licenseId])) {
                    $terminalStates[$licenseId] = $auditState;
                } elseif ($terminalStates[$licenseId] !== $auditState) {
                    $terminalStates[$licenseId] = 'REVOKED';
                }
            }
        }

        $rows = DB::table('business_license_tokens')
            ->get([
                'id',
                'business_id',
                'business_subscription_id',
                'token_version',
                'revoked_at',
                'lifecycle_state',
                $hasSupersededBy ? 'superseded_by_token_id' : 'id',
            ]);

        foreach ($rows as $row) {
            $licenseId = (string) $row->id;
            $explicitState = strtoupper(trim((string) ($row->lifecycle_state ?? '')));

            if (isset($terminalStates[$licenseId])) {
                $state = $terminalStates[$licenseId];
            } elseif (in_array($explicitState, ['REVOKED', 'INVALIDATED', 'EXPIRED'], true)) {
                $state = $explicitState;
            } elseif ($explicitState === 'SUPERSEDED'
                && isset($supersessionEvidence[$licenseId])
                && ! isset($supersessionEvidence[$licenseId]['conflicting'])
                && $row->revoked_at !== null) {
                $evidence = $supersessionEvidence[$licenseId];
                if ($hasSupersededBy
                    && (string) ($row->superseded_by_token_id ?? '') !== $evidence['replacement_license_id']) {
                    $state = 'REVOKED';
                } else {
                    $replacement = DB::table('business_license_tokens')
                        ->where('id', $evidence['replacement_license_id'])
                        ->where('business_id', (string) $row->business_id)
                        ->where('business_subscription_id', (string) $row->business_subscription_id)
                        ->where('token_version', $evidence['replacement_token_version'])
                        ->where('lifecycle_state', 'ACTIVE')
                        ->whereNull('revoked_at')
                        ->first(['id']);

                    $state = $replacement
                        && (int) $evidence['replacement_token_version'] > (int) $row->token_version
                        ? 'SUPERSEDED'
                        : 'REVOKED';
                }
            } else {
                $state = $explicitState === 'SUPERSEDED'
                    ? 'REVOKED'
                    : ($row->revoked_at !== null ? 'REVOKED' : 'ACTIVE');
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
        // Forward-only lifecycle data correction. Original ambiguous states cannot be reconstructed safely.
    }
};
