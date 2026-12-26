<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class InAppNotificationService
{
    public function __construct(
        private readonly ?FcmService $fcm = null,
    ) {}

    private function fcm(): FcmService
    {
        return $this->fcm ?? app(FcmService::class);
    }

    /**
     * Persist an in-app notification for specific users.
     *
     * @param  list<string>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function notifyUsers(
        array $userIds,
        string $title,
        string $body,
        array $data = [],
        ?string $businessId = null,
        ?string $category = null,
        ?string $dedupeKey = null,
        int $dedupeHours = 24,
    ): int {
        if (! Schema::hasTable('user_notifications')) {
            return 0;
        }

        $ids = array_values(array_unique(array_filter(array_map('strval', $userIds))));
        if ($ids === []) {
            return 0;
        }

        $type = $this->resolveType($data);
        $resolvedCategory = $this->resolveCategory($category, $type, $data);
        $targetScreen = $this->resolveTargetScreen($data);
        $resolvedBusinessId = $businessId ?? (isset($data['business_id']) && $data['business_id'] !== ''
            ? (string) $data['business_id']
            : null);

        $created = 0;
        $cutoff = $dedupeHours > 0 ? now()->subHours($dedupeHours) : null;

        foreach ($ids as $userId) {
            if ($dedupeKey !== null && $dedupeKey !== '' && $cutoff !== null) {
                $alreadySent = UserNotification::query()
                    ->where('user_id', $userId)
                    ->where('dedupe_key', $dedupeKey)
                    ->where('created_at', '>=', $cutoff)
                    ->exists();

                if ($alreadySent) {
                    continue;
                }
            }

            UserNotification::create([
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'business_id' => $resolvedBusinessId,
                'category' => $resolvedCategory,
                'type' => $type,
                'title' => mb_substr($title, 0, 255),
                'body' => $body,
                'target_screen' => $targetScreen,
                'data' => $data,
                'dedupe_key' => $dedupeKey,
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * Persist an in-app notification for all users belonging to a business.
     *
     * @param  array<string, mixed>  $data
     */
    public function notifyBusiness(
        string $businessId,
        string $title,
        string $body,
        array $data = [],
        ?string $category = null,
        ?string $dedupeKey = null,
        int $dedupeHours = 24,
    ): int {
        $userIds = $this->fcm()->resolveBusinessUserIds($businessId);
        if ($userIds === []) {
            return 0;
        }

        return $this->notifyUsers(
            userIds: $userIds,
            title: $title,
            body: $body,
            data: $data,
            businessId: $businessId,
            category: $category,
            dedupeKey: $dedupeKey,
            dedupeHours: $dedupeHours,
        );
    }

    /**
     * Persist an in-app broadcast notification for all active non-deleted users
     * (owners, staff, etc.) so desktop, web, and mobile users all receive it.
     *
     * @param  array<string, mixed>  $data
     */
    public function notifyAllUsers(
        string $title,
        string $body,
        array $data = [],
        ?string $category = 'BROADCAST',
        ?string $dedupeKey = null,
        int $dedupeHours = 24,
    ): int {
        if (! Schema::hasTable('user_notifications') || ! Schema::hasTable('users')) {
            return 0;
        }

        $totalCreated = 0;
        User::query()
            ->whereRaw('UPPER(status) = ?', ['ACTIVE'])
            ->where('is_deleted', 0)
            ->select(['id'])
            ->orderBy('id')
            ->chunk(200, function ($users) use (&$totalCreated, $title, $body, $data, $category, $dedupeKey, $dedupeHours): void {
                $userIds = $users->pluck('id')->map(static fn ($id): string => (string) $id)->all();
                $totalCreated += $this->notifyUsers(
                    userIds: $userIds,
                    title: $title,
                    body: $body,
                    data: $data,
                    businessId: null,
                    category: $category,
                    dedupeKey: $dedupeKey,
                    dedupeHours: $dedupeHours,
                );
            });

        return $totalCreated;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveType(array $data): string
    {
        $raw = trim((string) ($data['type'] ?? 'general'));

        return $raw !== '' ? mb_substr($raw, 0, 80) : 'general';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCategory(?string $explicitCategory, string $type, array $data): string
    {
        if ($explicitCategory !== null && trim($explicitCategory) !== '') {
            return strtoupper(mb_substr(trim($explicitCategory), 0, 40));
        }

        if (! empty($data['category'])) {
            return strtoupper(mb_substr(trim((string) $data['category']), 0, 40));
        }

        $lowerType = strtolower($type);

        return match (true) {
            str_contains($lowerType, 'subscription') || str_contains($lowerType, 'plan_upgrade') => 'SUBSCRIPTION',
            str_contains($lowerType, 'feature') || str_contains($lowerType, 'app_update') => 'FEATURE',
            str_contains($lowerType, 'password') || str_contains($lowerType, 'security') || str_contains($lowerType, 'account_') || str_contains($lowerType, 'kyc_') => 'SECURITY',
            in_array($lowerType, [
                'invoice_created', 'invoice_settled', 'invoice_cancelled',
                'purchase_created', 'purchase_approved', 'return_created',
                'expense_created', 'low_stock', 'out_of_stock', 'low_stock_summary',
                'stock_damage', 'stock_transfer_dispatched', 'stock_transfer_received',
                'stock_transfer_cancelled', 'khata_payment_received', 'supplier_refund_recorded',
                'quotation_finalized', 'quotation_cancelled', 'attendance_recorded',
                'attendance_approved', 'salary_disbursed', 'salary_paid', 'advance_recorded',
            ], true) => 'OPERATIONAL',
            default => 'SYSTEM',
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveTargetScreen(array $data): ?string
    {
        $screen = trim((string) ($data['target_screen'] ?? ''));

        return $screen !== '' ? mb_substr($screen, 0, 80) : null;
    }
}
