<?php

use App\Models\SubscriptionPayment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_payments')) {
            return;
        }

        $hasVerifiedSlot = Schema::hasColumn('subscription_payments', 'verified_reference_slot');
        $hasRefundSlot = Schema::hasColumn('subscription_payments', 'refund_reference_slot');

        $caseInsensitiveIndex = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        $rows = DB::table('subscription_payments')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get([
                'id',
                'business_id',
                'gateway_provider',
                'payment_reference',
                'refund_reference',
                'status',
            ]);

        $verifiedGroups = [];
        $refundGroups = [];
        $slotUpdates = [];

        foreach ($rows as $row) {
            $verifiedSlot = SubscriptionPayment::buildVerifiedReferenceSlot(
                $row->gateway_provider,
                $row->payment_reference,
                (string) $row->status,
            );
            $refundSlot = SubscriptionPayment::buildRefundReferenceSlot(
                $row->gateway_provider,
                $row->refund_reference,
                (string) $row->status,
            );

            $slotUpdates[] = [
                'id' => (string) $row->id,
                'verified_reference_slot' => $verifiedSlot,
                'refund_reference_slot' => $refundSlot,
            ];

            if ($verifiedSlot !== null) {
                $key = $caseInsensitiveIndex ? mb_strtolower($verifiedSlot, 'UTF-8') : $verifiedSlot;
                $verifiedGroups[$key][] = [
                    'id' => (string) $row->id,
                    'business_id' => (string) $row->business_id,
                    'provider' => (string) ($row->gateway_provider ?? ''),
                    'reference' => (string) ($row->payment_reference ?? ''),
                    'status' => (string) $row->status,
                    'slot' => $verifiedSlot,
                ];
            }

            if ($refundSlot !== null) {
                $key = $caseInsensitiveIndex ? mb_strtolower($refundSlot, 'UTF-8') : $refundSlot;
                $refundGroups[$key][] = [
                    'id' => (string) $row->id,
                    'business_id' => (string) $row->business_id,
                    'provider' => (string) ($row->gateway_provider ?? ''),
                    'reference' => (string) ($row->refund_reference ?? ''),
                    'status' => (string) $row->status,
                    'slot' => $refundSlot,
                ];
            }
        }

        $collisions = [];

        foreach ($verifiedGroups as $entries) {
            if (count($entries) > 1) {
                $collisions[] = sprintf(
                    'verified_reference_slot collision [slot=%s, provider=%s, reference=%s]: %s',
                    $entries[0]['slot'],
                    $entries[0]['provider'],
                    $entries[0]['reference'],
                    implode(', ', array_map(
                        static fn (array $e): string => "payment_id={$e['id']} (business_id={$e['business_id']}, status={$e['status']})",
                        $entries
                    ))
                );
            }
        }

        foreach ($refundGroups as $entries) {
            if (count($entries) > 1) {
                $collisions[] = sprintf(
                    'refund_reference_slot collision [slot=%s, provider=%s, reference=%s]: %s',
                    $entries[0]['slot'],
                    $entries[0]['provider'],
                    $entries[0]['reference'],
                    implode(', ', array_map(
                        static fn (array $e): string => "payment_id={$e['id']} (business_id={$e['business_id']}, status={$e['status']})",
                        $entries
                    ))
                );
            }
        }

        if ($collisions !== []) {
            throw new RuntimeException(
                'Cannot create unique payment/refund reference constraints due to existing collisions: '
                .implode(' | ', $collisions)
            );
        }

        if (! $hasVerifiedSlot || ! $hasRefundSlot) {
            Schema::table('subscription_payments', function (Blueprint $table) use ($hasVerifiedSlot, $hasRefundSlot): void {
                if (! $hasVerifiedSlot) {
                    $table->string('verified_reference_slot', 255)->nullable()->after('payment_reference');
                }
                if (! $hasRefundSlot) {
                    $table->string('refund_reference_slot', 255)->nullable()->after('refund_reference');
                }
            });
        }

        DB::transaction(function () use ($slotUpdates): void {
            foreach ($slotUpdates as $update) {
                DB::table('subscription_payments')
                    ->where('id', $update['id'])
                    ->update([
                        'verified_reference_slot' => $update['verified_reference_slot'],
                        'refund_reference_slot' => $update['refund_reference_slot'],
                    ]);
            }
        }, 3);

        if (! $this->hasIndex('subscription_payments', 'sp_verified_ref_slot_unique')
            || ! $this->hasIndex('subscription_payments', 'sp_refund_ref_slot_unique')) {
            Schema::table('subscription_payments', function (Blueprint $table): void {
                if (! $this->hasIndex('subscription_payments', 'sp_verified_ref_slot_unique')) {
                    $table->unique('verified_reference_slot', 'sp_verified_ref_slot_unique');
                }
                if (! $this->hasIndex('subscription_payments', 'sp_refund_ref_slot_unique')) {
                    $table->unique('refund_reference_slot', 'sp_refund_ref_slot_unique');
                }
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('subscription_payments')) {
            return;
        }

        Schema::table('subscription_payments', function (Blueprint $table): void {
            if ($this->hasIndex('subscription_payments', 'sp_verified_ref_slot_unique')) {
                $table->dropUnique('sp_verified_ref_slot_unique');
            }
            if ($this->hasIndex('subscription_payments', 'sp_refund_ref_slot_unique')) {
                $table->dropUnique('sp_refund_ref_slot_unique');
            }
            if (Schema::hasColumn('subscription_payments', 'verified_reference_slot')) {
                $table->dropColumn('verified_reference_slot');
            }
            if (Schema::hasColumn('subscription_payments', 'refund_reference_slot')) {
                $table->dropColumn('refund_reference_slot');
            }
        });
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        $indexes = Schema::getIndexes($table);
        foreach ($indexes as $index) {
            if (($index['name'] ?? null) === $indexName) {
                return true;
            }
        }

        return false;
    }
};
