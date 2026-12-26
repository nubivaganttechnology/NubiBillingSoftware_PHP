<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SyncController;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paginated, multi-field business directory search for Platform SuperUser operations.
 * Preserves exact business_id per row and never merges distinct businesses by email or owner.
 */
class SuperUserBusinessSearchService
{
    /**
     * Search businesses with pagination and multi-field filtering.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     businesses: list<array<string, mixed>>,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int}
     * }
     */
    public function search(array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);

        if (! Schema::hasTable('businesses')) {
            return $this->emptyPage($page, $perPage);
        }

        $q = strtolower(trim((string) ($filters['q'] ?? $filters['search'] ?? '')));
        $businessIdFilter = strtolower(trim((string) ($filters['business_id'] ?? '')));
        $businessNameFilter = strtolower(trim((string) ($filters['business_name'] ?? '')));
        $emailFilter = strtolower(trim((string) ($filters['email'] ?? '')));
        $ownerEmailFilter = strtolower(trim((string) ($filters['owner_email'] ?? '')));
        $phoneFilter = strtolower(trim((string) ($filters['phone'] ?? '')));
        $statusFilter = strtoupper(trim((string) ($filters['status'] ?? 'ALL')));

        $hasBizIdCol = Schema::hasColumn('businesses', 'business_id');
        $hasOwnerUidCol = Schema::hasColumn('businesses', 'owner_uid');
        $hasNameCol = Schema::hasColumn('businesses', 'name');
        $hasStatusCol = Schema::hasColumn('businesses', 'status');
        $hasIsDeletedCol = Schema::hasColumn('businesses', 'is_deleted');
        $hasPayloadCol = Schema::hasColumn('businesses', 'payload');
        $hasCreatedAtCol = Schema::hasColumn('businesses', 'created_at');

        $selectCols = ['id'];
        if ($hasBizIdCol) {
            $selectCols[] = 'business_id';
        }
        if ($hasOwnerUidCol) {
            $selectCols[] = 'owner_uid';
        }
        if ($hasNameCol) {
            $selectCols[] = 'name';
        }
        if ($hasStatusCol) {
            $selectCols[] = 'status';
        }
        if ($hasPayloadCol) {
            $selectCols[] = 'payload';
        }
        if ($hasCreatedAtCol) {
            $selectCols[] = 'created_at';
        }

        $query = DB::table('businesses')->select($selectCols);
        if ($hasIsDeletedCol) {
            $query->where('is_deleted', 0);
        }

        $rows = $query->get();
        if ($rows->isEmpty()) {
            return $this->emptyPage($page, $perPage);
        }

        $decodedRows = [];
        $referencedOwnerUids = [];
        $missingOwnerBizIds = [];

        foreach ($rows as $row) {
            $fields = $this->decodePayloadFields($hasPayloadCol ? ($row->payload ?? null) : null);
            $businessId = trim((string) ($fields['businessId'] ?? $fields['business_id'] ?? ($hasBizIdCol ? ($row->business_id ?? '') : '') ?: $row->id));
            if ($businessId === '') {
                $businessId = (string) $row->id;
            }
            $ownerUid = trim((string) ($fields['ownerUid'] ?? $fields['owner_uid'] ?? ($hasOwnerUidCol ? ($row->owner_uid ?? '') : '')));

            if ($ownerUid !== '') {
                $referencedOwnerUids[$ownerUid] = true;
            } else {
                $missingOwnerBizIds[$businessId] = true;
                $missingOwnerBizIds[(string) $row->id] = true;
            }

            $decodedRows[] = [
                'row' => $row,
                'fields' => $fields,
                'businessId' => $businessId,
                'ownerUid' => $ownerUid,
            ];
        }

        $ownersById = $this->loadUsersByIds(array_keys($referencedOwnerUids));
        $fallbackOwnersByBizId = $this->loadFallbackOwnersByBusinessIds(array_keys($missingOwnerBizIds));

        $matched = [];
        foreach ($decodedRows as $entry) {
            $row = $entry['row'];
            $fields = $entry['fields'];
            $businessId = $entry['businessId'];
            $ownerUid = $entry['ownerUid'];

            $ownerUser = $ownerUid !== ''
                ? ($ownersById[$ownerUid] ?? null)
                : ($fallbackOwnersByBizId[$businessId] ?? $fallbackOwnersByBizId[(string) $row->id] ?? null);

            if ($ownerUid === '' && $ownerUser !== null) {
                $ownerUid = (string) $ownerUser->id;
            }

            $businessName = trim((string) ($fields['businessName'] ?? $fields['business_name'] ?? $fields['name'] ?? ($hasNameCol ? ($row->name ?? '') : '')));
            $registeredEmail = $this->nullableTrimmed($fields['email'] ?? null);
            $businessPhone = $this->nullableTrimmed($fields['phone'] ?? null);
            $ownerName = $ownerUser !== null ? $this->nullableTrimmed($ownerUser->name ?? null) : null;
            $ownerEmail = $ownerUser !== null ? $this->nullableTrimmed($ownerUser->email ?? null) : null;
            $ownerPhone = $ownerUser !== null ? $this->nullableTrimmed($ownerUser->phone ?? null) : null;
            $mobileNumber = $businessPhone ?? $ownerPhone;

            $rawStatus = trim((string) ($fields['status'] ?? ($hasStatusCol ? ($row->status ?? '') : '')));
            $isActiveField = $fields['isActive'] ?? null;
            $businessStatus = $this->normalizeStatus($rawStatus, $isActiveField);
            $isActive = $businessStatus === 'ACTIVE';

            if ($statusFilter !== '' && $statusFilter !== 'ALL' && $businessStatus !== $statusFilter) {
                continue;
            }

            if ($businessIdFilter !== '' && ! str_contains(strtolower($businessId), $businessIdFilter)) {
                continue;
            }

            if ($businessNameFilter !== '' && ! str_contains(strtolower($businessName), $businessNameFilter)) {
                continue;
            }

            if ($emailFilter !== '') {
                $matchesReg = $registeredEmail !== null && str_contains(strtolower($registeredEmail), $emailFilter);
                $matchesOwn = $ownerEmail !== null && str_contains(strtolower($ownerEmail), $emailFilter);
                if (! $matchesReg && ! $matchesOwn) {
                    continue;
                }
            }

            if ($ownerEmailFilter !== '' && ($ownerEmail === null || ! str_contains(strtolower($ownerEmail), $ownerEmailFilter))) {
                continue;
            }

            if ($phoneFilter !== '' && ! $this->matchesPhone($phoneFilter, $businessPhone, $ownerPhone)) {
                continue;
            }

            if ($q !== '') {
                $matchesAny = str_contains(strtolower($businessId), $q)
                    || str_contains(strtolower($businessName), $q)
                    || ($registeredEmail !== null && str_contains(strtolower($registeredEmail), $q))
                    || ($ownerEmail !== null && str_contains(strtolower($ownerEmail), $q))
                    || $this->matchesPhone($q, $businessPhone, $ownerPhone);

                if (! $matchesAny) {
                    continue;
                }
            }

            $createdAt = $fields['createdAt'] ?? ($hasCreatedAtCol ? ($row->created_at ?? null) : null);
            $businessTypeName = $this->nullableTrimmed($fields['businessTypeName'] ?? $fields['businessType'] ?? null);

            $matched[] = [
                'rank' => $this->computeRelevanceRank($q, $businessIdFilter, $businessId, $businessName),
                'record' => [
                    'business_id' => $businessId,
                    'business_name' => $businessName,
                    'registered_email' => $registeredEmail,
                    'owner_uid' => $ownerUid !== '' ? $ownerUid : null,
                    'owner_name' => $ownerName,
                    'owner_email' => $ownerEmail,
                    'mobile_number' => $mobileNumber,
                    'owner_phone' => $ownerPhone,
                    'business_status' => $businessStatus,
                    'is_active' => $isActive,
                    'business_type_name' => $businessTypeName,
                    'created_at' => $createdAt !== null ? (string) $createdAt : null,
                ],
            ];
        }

        usort($matched, static function (array $a, array $b): int {
            $rankCmp = $a['rank'] <=> $b['rank'];
            if ($rankCmp !== 0) {
                return $rankCmp;
            }
            $nameCmp = strcasecmp((string) $a['record']['business_name'], (string) $b['record']['business_name']);
            if ($nameCmp !== 0) {
                return $nameCmp;
            }

            return strcmp((string) $a['record']['business_id'], (string) $b['record']['business_id']);
        });

        $total = count($matched);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $effectivePage = min($page, $lastPage);
        $offset = ($effectivePage - 1) * $perPage;
        $pageItems = array_map(
            static fn (array $item): array => $item['record'],
            array_slice($matched, $offset, $perPage)
        );

        return [
            'businesses' => array_values($pageItems),
            'pagination' => [
                'current_page' => $effectivePage,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPage(int $page, int $perPage): array
    {
        return [
            'businesses' => [],
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => 0,
                'last_page' => 1,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayloadFields(mixed $rawPayload): array
    {
        if ($rawPayload === null || $rawPayload === '') {
            return [];
        }
        $payload = is_array($rawPayload) ? $rawPayload : (json_decode((string) $rawPayload, true) ?: []);
        $rawFields = $payload['fields'] ?? $payload;
        if (! is_array($rawFields)) {
            return [];
        }

        return class_exists(SyncController::class)
            ? SyncController::decodeFields($rawFields)
            : $rawFields;
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, object>
     */
    private function loadUsersByIds(array $userIds): array
    {
        if ($userIds === [] || ! Schema::hasTable('users')) {
            return [];
        }

        $cols = ['id', 'name', 'email', 'role'];
        if (Schema::hasColumn('users', 'phone')) {
            $cols[] = 'phone';
        }

        $map = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 500) as $chunk) {
            $query = User::query();
            if (Schema::hasColumn('users', 'deleted_at')) {
                $query = User::withTrashed();
            }
            foreach ($query->whereIn('id', $chunk)->get($cols) as $user) {
                $map[(string) $user->id] = $user;
            }
        }

        return $map;
    }

    /**
     * @param  list<string>  $businessIds
     * @return array<string, object>
     */
    private function loadFallbackOwnersByBusinessIds(array $businessIds): array
    {
        if ($businessIds === [] || ! Schema::hasTable('users') || ! Schema::hasColumn('users', 'business_id')) {
            return [];
        }

        $cols = ['id', 'name', 'email', 'role', 'business_id'];
        if (Schema::hasColumn('users', 'phone')) {
            $cols[] = 'phone';
        }

        $map = [];
        foreach (array_chunk(array_values(array_unique($businessIds)), 500) as $chunk) {
            $query = DB::table('users')->whereIn('business_id', $chunk);
            if (Schema::hasColumn('users', 'is_deleted')) {
                $query->where('is_deleted', 0);
            }
            foreach ($query->get($cols) as $user) {
                $bizId = (string) ($user->business_id ?? '');
                if ($bizId === '') {
                    continue;
                }
                $roleUpper = strtoupper((string) ($user->role ?? 'USER'));
                if (! isset($map[$bizId]) || $roleUpper !== 'STAFF') {
                    $map[$bizId] = $user;
                }
            }
        }

        return $map;
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeStatus(string $rawStatus, mixed $isActiveField): string
    {
        if ($isActiveField === false || $isActiveField === 0 || $isActiveField === '0') {
            return 'INACTIVE';
        }
        $upper = strtoupper($rawStatus);
        if ($upper === '') {
            return 'ACTIVE';
        }

        return $upper;
    }

    private function matchesPhone(string $needle, ?string $businessPhone, ?string $ownerPhone): bool
    {
        $needleDigits = preg_replace('/\D+/', '', $needle) ?? '';
        foreach ([$businessPhone, $ownerPhone] as $candidate) {
            if ($candidate === null) {
                continue;
            }
            if (str_contains(strtolower($candidate), $needle)) {
                return true;
            }
            if ($needleDigits !== '' && str_contains(preg_replace('/\D+/', '', $candidate) ?? '', $needleDigits)) {
                return true;
            }
        }

        return false;
    }

    private function computeRelevanceRank(string $q, string $bizIdFilter, string $businessId, string $businessName): int
    {
        $idLower = strtolower($businessId);
        $nameLower = strtolower($businessName);
        $needle = $bizIdFilter !== '' ? $bizIdFilter : $q;
        if ($needle === '') {
            return 5;
        }
        if ($idLower === $needle) {
            return 0;
        }
        if (str_starts_with($idLower, $needle)) {
            return 1;
        }
        if (str_contains($idLower, $needle)) {
            return 2;
        }
        if (str_starts_with($nameLower, $needle)) {
            return 3;
        }

        return 4;
    }
}
