<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Jobs\SendFcmNotificationJob;
use App\Models\User;
use App\Models\UserDeviceToken;
use App\Services\FcmService;
use App\Services\InAppNotificationService;
use App\Services\MasterDataAuditService;
use App\Services\SuperUserBusinessSearchService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SuperUserController extends Controller
{
    /**
     * List owner and staff accounts with their KYC review state, business linkage,
     * and creator attribution for the control center.
     */
    public function owners(Request $request): JsonResponse
    {
        $status = strtoupper((string) $request->query('status', 'ALL'));
        $accountType = strtoupper((string) $request->query('account_type', 'ALL'));
        $search = strtolower(trim((string) $request->query('search', '')));
        $limit = min(max((int) $request->query('limit', 100), 1), 200);

        $context = $this->loadAccountContext();

        $query = User::query()
            ->with(['documents' => fn ($documents) => $documents->orderBy('type')])
            ->whereRaw('UPPER(role) NOT IN (?, ?, ?, ?)', [
                'ADMIN',
                'SUPER_ADMIN',
                'DEVELOPER',
                'SUPER_USER',
            ]);

        if ($status === 'ACTIVE') {
            $query->whereRaw('UPPER(status) = ?', ['ACTIVE']);
        } elseif (in_array($status, ['INACTIVE', 'PENDING'], true)) {
            $query->whereRaw('UPPER(status) != ?', ['ACTIVE']);
        }

        if ($accountType === 'OWNERS') {
            $query->whereRaw('UPPER(role) != ?', ['STAFF']);
        } elseif ($accountType === 'STAFF') {
            $query->whereRaw('UPPER(role) = ?', ['STAFF']);
        } elseif ($accountType === 'NON_OWNER_CREATED') {
            $query->whereRaw('UPPER(role) = ?', ['STAFF']);
        }

        if ($search !== '') {
            $like = "%{$search}%";
            $matchingStaffUids = $this->findStaffUidsMatchingSearch($search, $context);
            $matchingOwnerUidsByBusiness = $this->findOwnerUidsMatchingBusinessSearch($search, $context);
            $query->where(function ($owners) use ($like, $matchingStaffUids, $matchingOwnerUidsByBusiness): void {
                $owners
                    ->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhere('phone', 'like', $like);
                if ($matchingStaffUids !== []) {
                    $owners->orWhereIn('id', $matchingStaffUids);
                }
                if ($matchingOwnerUidsByBusiness !== []) {
                    $owners->orWhereIn('id', $matchingOwnerUidsByBusiness);
                }
            });
        }

        $owners = $query
            ->orderByDesc('created_at')
            ->limit($accountType === 'NON_OWNER_CREATED' ? 200 : $limit)
            ->get();

        $lookupIds = [];
        foreach ($owners as $account) {
            if (! empty($account->created_by)) {
                $lookupIds[] = (string) $account->created_by;
            }
            $emp = $context['employeesByUid'][(string) $account->id] ?? null;
            if ($emp !== null) {
                if (! empty($emp['ownerUid'])) {
                    $lookupIds[] = (string) $emp['ownerUid'];
                }
                if (! empty($emp['createdByUid'])) {
                    $lookupIds[] = (string) $emp['createdByUid'];
                }
            }
            if (! empty($account->business_id) && isset($context['businessesByKey'][(string) $account->business_id]['ownerUid'])) {
                $lookupIds[] = (string) $context['businessesByKey'][(string) $account->business_id]['ownerUid'];
            }
        }

        $usersById = $owners->keyBy(fn (User $u): string => (string) $u->id)->all();
        $missingUserIds = array_values(array_diff(array_unique(array_filter($lookupIds)), array_keys($usersById)));
        if ($missingUserIds !== []) {
            foreach (User::withTrashed()->whereIn('id', $missingUserIds)->get() as $referencedUser) {
                $usersById[(string) $referencedUser->id] = $referencedUser;
            }
        }

        $mapped = $owners->map(function (User $owner) use ($context, $usersById): array {
            $roleUpper = strtoupper((string) ($owner->role ?? 'USER'));
            $isStaff = $roleUpper === 'STAFF';
            $emp = $context['employeesByUid'][(string) $owner->id] ?? null;

            $ownerId = null;
            $businessNames = [];
            $businessItemsById = [];
            $primaryBusinessId = $owner->business_id ? (string) $owner->business_id : null;
            $staffRoles = [];

            if ($isStaff) {
                $ownerId = (string) ($emp['ownerUid'] ?? '');
                $empBusinessIds = $emp['businessIds'] ?? [];
                if ($primaryBusinessId !== null && ! in_array($primaryBusinessId, $empBusinessIds, true)) {
                    $empBusinessIds[] = $primaryBusinessId;
                }
                foreach ($empBusinessIds as $bId) {
                    $biz = $context['businessesByKey'][(string) $bId] ?? null;
                    if ($biz !== null) {
                        $primaryBusinessId ??= $biz['id'];
                        $businessItemsById[$biz['id']] ??= [
                            'id' => $biz['id'],
                            'name' => $biz['name'],
                            'category' => $biz['category'],
                            'status' => $biz['status'],
                        ];
                        if ($biz['name'] !== '' && ! in_array($biz['name'], $businessNames, true)) {
                            $businessNames[] = $biz['name'];
                        }
                        if ($ownerId === '' && $biz['ownerUid'] !== '') {
                            $ownerId = $biz['ownerUid'];
                        }
                    }
                }
                foreach ($emp['roleIds'] ?? [] as $roleId) {
                    $label = $context['rolesById'][$roleId] ?? $this->humanizeRoleId($roleId);
                    if ($label !== '' && ! in_array($label, $staffRoles, true)) {
                        $staffRoles[] = $label;
                    }
                }
                if ($staffRoles === []) {
                    $staffRoles[] = 'Staff';
                }
            } else {
                $ownerId = (string) $owner->id;
                foreach ($context['businessesByOwner'][$ownerId] ?? [] as $biz) {
                    $primaryBusinessId ??= $biz['id'];
                    $businessItemsById[$biz['id']] ??= [
                        'id' => $biz['id'],
                        'name' => $biz['name'],
                        'category' => $biz['category'],
                        'status' => $biz['status'],
                    ];
                    if ($biz['name'] !== '' && ! in_array($biz['name'], $businessNames, true)) {
                        $businessNames[] = $biz['name'];
                    }
                }
                if ($businessItemsById === [] && $primaryBusinessId !== null && isset($context['businessesByKey'][$primaryBusinessId])) {
                    $biz = $context['businessesByKey'][$primaryBusinessId];
                    $businessItemsById[$biz['id']] = [
                        'id' => $biz['id'],
                        'name' => $biz['name'],
                        'category' => $biz['category'],
                        'status' => $biz['status'],
                    ];
                    if ($biz['name'] !== '') {
                        $businessNames[] = $biz['name'];
                    }
                }
            }

            $ownerUser = ($ownerId !== null && $ownerId !== '') ? ($usersById[$ownerId] ?? null) : null;
            $creatorId = ! empty($owner->created_by)
                ? (string) $owner->created_by
                : (! empty($emp['createdByUid']) ? (string) $emp['createdByUid'] : null);
            $creatorUser = $creatorId !== null ? ($usersById[$creatorId] ?? null) : null;
            $createdByName = $creatorUser?->name ?? ($emp['createdByName'] ?? null);
            $createdByEmail = $creatorUser?->email ?? ($emp['createdByEmail'] ?? null);

            $createdByOwner = null;
            $createdByRole = null;
            if ($isStaff) {
                if ($creatorId !== null && $creatorId !== '') {
                    $createdByOwner = ($ownerId !== null && $ownerId !== '' && $creatorId === $ownerId);
                    $createdByRole = $createdByOwner
                        ? 'OWNER'
                        : ($creatorUser ? strtoupper((string) $creatorUser->role) : ($emp['createdByRole'] ?? 'UNKNOWN'));
                }
            } elseif ($creatorId !== null && $creatorId !== '') {
                $createdByOwner = ($creatorId === (string) $owner->id);
                $createdByRole = $creatorUser ? strtoupper((string) $creatorUser->role) : 'UNKNOWN';
            } else {
                $createdByRole = 'SELF';
            }

            return [
                'id' => (string) $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'phone' => $owner->phone,
                'role' => $roleUpper,
                'isStaff' => $isStaff,
                'employeeId' => $emp['employeeId'] ?? null,
                'staffRoles' => $staffRoles,
                'staffRoleLabel' => $isStaff ? implode(', ', $staffRoles) : null,
                'ownerId' => ($ownerId !== null && $ownerId !== '') ? $ownerId : null,
                'ownerName' => $ownerUser?->name,
                'ownerEmail' => $ownerUser?->email,
                'businessId' => $primaryBusinessId,
                'businessName' => $businessNames !== [] ? implode(', ', $businessNames) : null,
                'businessNames' => $businessNames,
                'businesses' => array_values($businessItemsById),
                'createdBy' => $creatorId,
                'createdByName' => $createdByName,
                'createdByEmail' => $createdByEmail,
                'createdByRole' => $createdByRole,
                'createdByOwner' => $createdByOwner,
                'status' => strtoupper((string) $owner->status),
                'isActive' => $owner->isActive(),
                'isEmailVerified' => $owner->email_verified_at !== null,
                'emailVerifiedAt' => $owner->email_verified_at?->toIso8601String(),
                'registeredAt' => $owner->created_at?->toIso8601String(),
                'activatedAt' => $owner->activated_at?->toIso8601String(),
                'activatedBy' => $owner->activated_by ? (string) $owner->activated_by : null,
                'documents' => $owner->documents->map(fn ($document): array => [
                    'id' => (string) $document->id,
                    'type' => strtoupper((string) $document->type),
                    'status' => strtoupper((string) $document->status),
                    'rejectReason' => $document->reject_reason,
                    'reviewedAt' => $document->reviewed_at?->toIso8601String(),
                    'hasFile' => $document->file_path !== null,
                ])->values()->all(),
            ];
        });

        if ($accountType === 'NON_OWNER_CREATED') {
            $mapped = $mapped->filter(fn (array $item): bool => $item['createdByOwner'] === false)->take($limit);
        }

        $result = $mapped->values()->all();

        return ApiResponse::success([
            'owners' => $result,
            'total' => count($result),
        ], 'Owner accounts retrieved.');
    }

    /**
     * Load businesses, roles, and employee mappings once for account attribution.
     *
     * @return array{
     *     businessesByKey: array<string, array{id: string, name: string, ownerUid: string}>,
     *     businessesByOwner: array<string, list<array{id: string, name: string, ownerUid: string}>>,
     *     rolesById: array<string, string>,
     *     employeesByUid: array<string, array{employeeId: string, ownerUid: string, businessIds: list<string>, roleIds: list<string>, createdByUid: ?string, createdByName: ?string, createdByEmail: ?string, createdByRole: ?string}>
     * }
     */
    private function loadAccountContext(): array
    {
        $businessesByKey = [];
        $businessesByOwner = [];

        if (Schema::hasTable('businesses')) {
            foreach (DB::table('businesses')->where('is_deleted', 0)->get() as $row) {
                $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
                $rawFields = $payload['fields'] ?? $payload;
                $fields = class_exists(SyncController::class)
                    ? SyncController::decodeFields($rawFields)
                    : $rawFields;

                $bizId = (string) ($fields['businessId'] ?? $row->business_id ?? $row->id);
                $bizName = trim((string) ($fields['businessName'] ?? $fields['name'] ?? $row->name ?? ''));
                $ownerUid = (string) ($fields['ownerUid'] ?? $row->owner_uid ?? '');
                $bizEmail = strtolower(trim((string) ($fields['email'] ?? '')));
                $bizPhone = trim((string) ($fields['phone'] ?? ''));
                $bizCategory = trim((string) ($fields['businessTypeName'] ?? $fields['businessType'] ?? ''));
                $bizStatus = strtoupper(trim((string) ($fields['status'] ?? $row->status ?? 'ACTIVE')));
                if (($fields['isActive'] ?? null) === false) {
                    $bizStatus = 'INACTIVE';
                }
                $entry = [
                    'id' => $bizId,
                    'name' => $bizName,
                    'ownerUid' => $ownerUid,
                    'email' => $bizEmail,
                    'phone' => $bizPhone,
                    'category' => $bizCategory !== '' ? $bizCategory : null,
                    'status' => $bizStatus !== '' ? $bizStatus : 'ACTIVE',
                ];

                foreach (array_unique(array_filter([$bizId, (string) ($row->business_id ?? ''), (string) $row->id])) as $alias) {
                    $businessesByKey[$alias] = $entry;
                }
                if ($ownerUid !== '') {
                    $businessesByOwner[$ownerUid][] = $entry;
                }
            }
        }

        $rolesById = [];
        if (Schema::hasTable('roles')) {
            foreach (DB::table('roles')->where('is_deleted', 0)->get() as $row) {
                $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
                $rawFields = $payload['fields'] ?? $payload;
                $fields = class_exists(SyncController::class)
                    ? SyncController::decodeFields($rawFields)
                    : $rawFields;
                $roleId = (string) ($fields['roleId'] ?? $row->id);
                $roleName = trim((string) ($fields['roleName'] ?? $fields['name'] ?? ''));
                if ($roleId !== '' && $roleName !== '') {
                    $rolesById[$roleId] = $roleName;
                }
            }
        }

        $employeesByUid = [];
        if (Schema::hasTable('employees')) {
            foreach (DB::table('employees')->where('is_deleted', 0)->get() as $row) {
                $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
                $rawFields = $payload['fields'] ?? $payload;
                $fields = class_exists(SyncController::class)
                    ? SyncController::decodeFields($rawFields)
                    : $rawFields;
                $uid = trim((string) ($fields['uid'] ?? ''));
                if ($uid === '') {
                    continue;
                }

                $businessIds = $fields['businessIds'] ?? [];
                if (! is_array($businessIds)) {
                    $businessIds = $businessIds !== '' ? [$businessIds] : [];
                }
                if (! empty($row->business_id) && ! in_array((string) $row->business_id, $businessIds, true)) {
                    $businessIds[] = (string) $row->business_id;
                }

                $roleIds = $fields['roleIds'] ?? (isset($fields['roleId']) ? [$fields['roleId']] : []);
                if (! is_array($roleIds)) {
                    $roleIds = $roleIds !== '' ? [$roleIds] : [];
                }

                $employeesByUid[$uid] = [
                    'employeeId' => (string) $row->id,
                    'ownerUid' => trim((string) ($fields['ownerUid'] ?? '')),
                    'businessIds' => array_values(array_filter(array_map('strval', $businessIds))),
                    'roleIds' => array_values(array_filter(array_map('strval', $roleIds))),
                    'createdByUid' => ! empty($fields['createdByUid']) ? (string) $fields['createdByUid'] : null,
                    'createdByName' => ! empty($fields['createdByName']) ? (string) $fields['createdByName'] : null,
                    'createdByEmail' => ! empty($fields['createdByEmail']) ? (string) $fields['createdByEmail'] : null,
                    'createdByRole' => ! empty($fields['createdByRole']) ? (string) $fields['createdByRole'] : null,
                ];
            }
        }

        return [
            'businessesByKey' => $businessesByKey,
            'businessesByOwner' => $businessesByOwner,
            'rolesById' => $rolesById,
            'employeesByUid' => $employeesByUid,
        ];
    }

    /**
     * Find staff UIDs whose owner, creator, business, or role matches a search string.
     *
     * @return list<string>
     */
    private function findStaffUidsMatchingSearch(string $search, array $context): array
    {
        $like = "%{$search}%";
        $matchingUserIds = User::query()
            ->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
            })
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $matchingBusinessIds = [];
        foreach ($context['businessesByKey'] as $key => $biz) {
            if ($this->businessMatchesSearch($biz, $search)) {
                $matchingBusinessIds[] = (string) $key;
                $matchingBusinessIds[] = (string) $biz['id'];
            }
        }

        $uids = [];
        foreach ($context['employeesByUid'] as $uid => $emp) {
            if (in_array($emp['ownerUid'], $matchingUserIds, true)
                || ($emp['createdByUid'] !== null && in_array($emp['createdByUid'], $matchingUserIds, true))
                || array_intersect($emp['businessIds'], $matchingBusinessIds) !== []) {
                $uids[] = (string) $uid;

                continue;
            }
            foreach ($emp['roleIds'] as $roleId) {
                $label = strtolower($context['rolesById'][$roleId] ?? $this->humanizeRoleId($roleId));
                if (str_contains($label, $search)) {
                    $uids[] = (string) $uid;
                    break;
                }
            }
        }

        return array_values(array_unique($uids));
    }

    /**
     * Find owner UIDs whose linked businesses match a search string.
     *
     * @return list<string>
     */
    private function findOwnerUidsMatchingBusinessSearch(string $search, array $context): array
    {
        $ownerUids = [];
        foreach ($context['businessesByOwner'] as $ownerUid => $businesses) {
            foreach ($businesses as $biz) {
                if ($this->businessMatchesSearch($biz, $search)) {
                    $ownerUids[] = (string) $ownerUid;
                    break;
                }
            }
        }

        return array_values(array_unique($ownerUids));
    }

    /**
     * @param  array<string, mixed>  $biz
     */
    private function businessMatchesSearch(array $biz, string $search): bool
    {
        return str_contains(strtolower((string) ($biz['id'] ?? '')), $search)
            || str_contains(strtolower((string) ($biz['name'] ?? '')), $search)
            || str_contains(strtolower((string) ($biz['email'] ?? '')), $search)
            || str_contains(strtolower((string) ($biz['phone'] ?? '')), $search);
    }

    /**
     * Paginated Central Business Search for Platform SuperUser operations.
     */
    public function searchBusinesses(Request $request, SuperUserBusinessSearchService $searchService): JsonResponse
    {
        $result = $searchService->search([
            'q' => $request->query('q', $request->query('search', '')),
            'business_id' => $request->query('business_id', ''),
            'business_name' => $request->query('business_name', ''),
            'email' => $request->query('email', ''),
            'owner_email' => $request->query('owner_email', ''),
            'phone' => $request->query('phone', ''),
            'status' => $request->query('status', 'ALL'),
            'page' => $request->query('page', 1),
            'per_page' => $request->query('per_page', 20),
        ]);

        return ApiResponse::success($result, 'Businesses retrieved successfully.');
    }

    private function humanizeRoleId(string $roleId): string
    {
        $clean = preg_replace('/^ROLE_/i', '', trim($roleId)) ?? trim($roleId);
        $clean = str_replace(['_', '-'], ' ', $clean);

        return ucwords(strtolower($clean));
    }

    /**
     * Get live active user sessions with real-time screening.
     */
    public function liveSessions(Request $request): JsonResponse
    {
        $status = strtoupper($request->query('status', 'ALL'));
        $platform = $request->query('platform');
        $businessId = $request->query('business_id');
        $search = strtolower(trim((string) $request->query('search', '')));
        $limit = min(max((int) $request->query('limit', 50), 1), 200);

        $now = Carbon::now();
        $onlineThreshold = $now->copy()->subMinutes(3);

        $query = DB::table('app_user_sessions');

        if ($businessId) {
            $query->where('business_id', $businessId);
        }
        if ($platform && $platform !== 'ALL') {
            $query->where('device_platform', strtolower($platform));
        }

        if ($status === 'ONLINE') {
            $query->where('status', '!=', 'LOGGED_OUT')
                ->where('last_heartbeat_at', '>=', $onlineThreshold);
        } elseif ($status === 'LOGGED_OUT') {
            $query->where('status', 'LOGGED_OUT');
        } elseif ($status === 'IDLE') {
            $query->where('status', '!=', 'LOGGED_OUT')
                ->where('last_heartbeat_at', '<', $onlineThreshold);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where(DB::raw('LOWER(user_name)'), 'like', "%{$search}%")
                    ->orWhere(DB::raw('LOWER(user_email)'), 'like', "%{$search}%")
                    ->orWhere(DB::raw('LOWER(business_name)'), 'like', "%{$search}%")
                    ->orWhere(DB::raw('LOWER(current_screen)'), 'like', "%{$search}%")
                    ->orWhere(DB::raw('LOWER(session_id)'), 'like', "%{$search}%");
            });
        }

        $sessions = $query->orderBy('last_heartbeat_at', 'desc')->limit($limit)->get();

        $data = $sessions->map(function ($s) use ($onlineThreshold) {
            $lastHeartbeat = Carbon::parse($s->last_heartbeat_at);
            $isLiveOnline = ($s->status !== 'LOGGED_OUT' && $lastHeartbeat->gte($onlineThreshold));

            return [
                'sessionId' => $s->session_id,
                'userId' => $s->user_id,
                'userName' => $s->user_name,
                'userEmail' => $s->user_email,
                'role' => $s->role,
                'businessId' => $s->business_id,
                'businessName' => $s->business_name ?? 'Primary Store',
                'outletId' => $s->outlet_id,
                'outletName' => $s->outlet_name ?? 'Main Outlet',
                'platform' => $s->device_platform,
                'deviceInfo' => $s->device_info,
                'appVersion' => $s->app_version,
                'ipAddress' => $s->ip_address,
                'currentScreen' => $s->current_screen,
                'currentAction' => $s->current_action,
                'status' => $s->status === 'LOGGED_OUT' ? 'LOGGED_OUT' : ($isLiveOnline ? 'ONLINE' : 'IDLE'),
                'isLiveOnline' => $isLiveOnline,
                'loginAt' => Carbon::parse($s->login_at)->toIso8601String(),
                'lastHeartbeatAt' => $lastHeartbeat->toIso8601String(),
                'lastActiveAgo' => $lastHeartbeat->diffForHumans(),
                'logoutAt' => $s->logout_at ? Carbon::parse($s->logout_at)->toIso8601String() : null,
                'metadata' => json_decode($s->metadata ?: '{}', true),
            ];
        });

        return ApiResponse::success([
            'sessions' => $data,
            'total' => count($data),
            'onlineCount' => $data->where('isLiveOnline', true)->count(),
        ], 'Live user sessions retrieved.');
    }

    /**
     * Dashboard overview & analytics for developer tracking.
     */
    public function overview(Request $request): JsonResponse
    {
        $now = Carbon::now();
        $onlineThreshold = $now->copy()->subMinutes(3);
        $todayStart = Carbon::today();

        // 1. Live Online Users
        $liveOnlineCount = DB::table('app_user_sessions')
            ->where('status', '!=', 'LOGGED_OUT')
            ->where('last_heartbeat_at', '>=', $onlineThreshold)
            ->count();

        // 2. Today's Total Logins
        $todayLogins = DB::table('app_user_sessions')
            ->where('login_at', '>=', $todayStart)
            ->count();

        // 3. Unique Active Businesses Today
        $activeBusinessesToday = DB::table('app_user_sessions')
            ->where('last_heartbeat_at', '>=', $todayStart)
            ->distinct('business_id')
            ->count('business_id');

        // 4. Live Screen Breakdown (What screens are users viewing right now)
        $liveScreens = DB::table('app_user_sessions')
            ->select('current_screen', DB::raw('count(*) as count'))
            ->where('status', '!=', 'LOGGED_OUT')
            ->where('last_heartbeat_at', '>=', $onlineThreshold)
            ->groupBy('current_screen')
            ->orderBy('count', 'desc')
            ->get();

        // 5. Platform Breakdown
        $platforms = DB::table('app_user_sessions')
            ->select('device_platform', DB::raw('count(*) as count'))
            ->where('last_heartbeat_at', '>=', $todayStart)
            ->groupBy('device_platform')
            ->get();

        // 6. Recent Screen Transitions
        $recentTraces = DB::table('app_screen_traces')
            ->orderBy('created_at', 'desc')
            ->limit(15)
            ->get()
            ->map(fn ($t) => [
                'screen' => $t->screen_name,
                'previousScreen' => $t->previous_screen,
                'platform' => $t->device_platform,
                'durationSeconds' => $t->duration_seconds,
                'createdAt' => Carbon::parse($t->created_at)->toIso8601String(),
                'timeAgo' => Carbon::parse($t->created_at)->diffForHumans(),
            ]);

        // 7. Active Feature Flags Count
        $activeFlagsCount = DB::table('app_remote_feature_flags')->where('is_enabled', 1)->count();
        $totalFlagsCount = DB::table('app_remote_feature_flags')->count();

        return ApiResponse::success([
            'metrics' => [
                'liveOnlineUsers' => $liveOnlineCount,
                'todayLogins' => $todayLogins,
                'activeBusinessesToday' => max($activeBusinessesToday, 1),
                'activeFeatureFlags' => "$activeFlagsCount / $totalFlagsCount",
            ],
            'liveScreenBreakdown' => $liveScreens,
            'platformDistribution' => $platforms,
            'recentScreenTransitions' => $recentTraces,
            'serverTime' => $now->toIso8601String(),
        ], 'Developer tracking overview generated.');
    }

    /**
     * Get real-time screen traces.
     */
    public function screenTraces(Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 50), 1), 200);
        $traces = DB::table('app_screen_traces')
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'sessionId' => $t->session_id,
                'userId' => $t->user_id,
                'screenName' => $t->screen_name,
                'previousScreen' => $t->previous_screen,
                'durationSeconds' => $t->duration_seconds,
                'platform' => $t->device_platform,
                'createdAt' => Carbon::parse($t->created_at)->toIso8601String(),
                'timeAgo' => Carbon::parse($t->created_at)->diffForHumans(),
            ]);

        return ApiResponse::success([
            'traces' => $traces,
            'total' => count($traces),
        ], 'Screen traces retrieved.');
    }

    /**
     * List all remote feature flags and kill switches.
     */
    public function featureFlags(Request $request): JsonResponse
    {
        $flags = DB::table('app_remote_feature_flags')
            ->orderBy('category')
            ->orderBy('feature_name')
            ->get()
            ->map(fn ($f) => [
                'id' => $f->id,
                'key' => $f->feature_key,
                'name' => $f->feature_name,
                'description' => $f->description,
                'category' => $f->category,
                'isEnabled' => (bool) $f->is_enabled,
                'targetBusinessId' => $f->target_business_id,
                'targetPlatform' => $f->target_platform,
                'minAppVersion' => $f->min_app_version,
                'disabledReason' => $f->disabled_reason,
                'updatedBy' => $f->updated_by,
                'updatedAt' => Carbon::parse($f->updated_at)->toIso8601String(),
            ]);

        return ApiResponse::success([
            'flags' => $flags,
            'total' => count($flags),
        ], 'Feature flags retrieved.');
    }

    /**
     * Remote Toggle Kill Switch for any feature.
     */
    public function toggleFeature(Request $request): JsonResponse
    {
        $featureKey = $request->input('feature_key') ?? $request->input('featureKey');
        $hasEnabled = $request->has('is_enabled') || $request->has('isEnabled');

        if (! $featureKey || ! $hasEnabled) {
            return ApiResponse::error('feature_key and is_enabled (boolean) are required.', 422);
        }

        $isEnabled = $request->has('is_enabled')
            ? $request->boolean('is_enabled')
            : $request->boolean('isEnabled');

        $disabledReason = $request->input('disabled_reason') ?? $request->input('disabledReason');
        $targetBusinessId = $request->input('target_business_id') ?? $request->input('targetBusinessId');

        $now = Carbon::now();
        $user = $request->user();

        $flag = DB::table('app_remote_feature_flags')->where('feature_key', $featureKey)->first();
        if (! $flag) {
            return ApiResponse::error('Feature flag not found.', 404);
        }

        DB::table('app_remote_feature_flags')
            ->where('feature_key', $featureKey)
            ->update([
                'is_enabled' => $isEnabled ? 1 : 0,
                'disabled_reason' => $isEnabled ? null : ($disabledReason ?? 'Disabled by Super User'),
                'target_business_id' => $targetBusinessId ?? $flag->target_business_id,
                'updated_by' => $user?->name ?? 'Super User',
                'updated_at' => $now,
            ]);

        $stateLabel = $isEnabled ? 'ENABLED' : 'DISABLED (KILLED)';

        return ApiResponse::success([
            'feature_key' => $featureKey,
            'is_enabled' => (bool) $isEnabled,
            'state' => $stateLabel,
            'updated_at' => $now->toIso8601String(),
        ], "Feature {$featureKey} successfully {$stateLabel}.");
    }

    /**
     * Create or edit a feature flag.
     */
    public function saveFeature(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'feature_key' => 'required|string',
            'feature_name' => 'required|string',
            'description' => 'nullable|string',
            'category' => 'nullable|string',
            'is_enabled' => 'nullable|boolean',
            'target_business_id' => 'nullable|string',
            'target_platform' => 'nullable|string',
            'disabled_reason' => 'nullable|string',
        ]);

        $now = Carbon::now();
        $user = $request->user();

        DB::table('app_remote_feature_flags')->updateOrInsert(
            ['feature_key' => $validated['feature_key']],
            [
                'feature_name' => $validated['feature_name'],
                'description' => $validated['description'] ?? null,
                'category' => strtoupper($validated['category'] ?? 'MODULE'),
                'is_enabled' => isset($validated['is_enabled']) ? ($validated['is_enabled'] ? 1 : 0) : 1,
                'target_business_id' => $validated['target_business_id'] ?? null,
                'target_platform' => $validated['target_platform'] ?? null,
                'disabled_reason' => $validated['disabled_reason'] ?? null,
                'updated_by' => $user?->name ?? 'Super User',
                'updated_at' => $now,
            ]
        );

        return ApiResponse::success([
            'feature_key' => $validated['feature_key'],
            'updated_at' => $now->toIso8601String(),
        ], 'Feature flag saved successfully.');
    }

    /**
     * Ensure the app_user_feature_overrides table exists.
     */
    private static function ensureUserOverridesTable(): void
    {
        if (! Schema::hasTable('app_user_feature_overrides')) {
            Schema::create('app_user_feature_overrides', function (Blueprint $table) {
                $table->id();
                $table->string('user_id')->index();
                $table->string('user_email')->nullable();
                $table->string('user_name')->nullable();
                $table->string('feature_key')->index();
                $table->boolean('is_enabled')->default(false);
                $table->string('disabled_reason')->nullable();
                $table->string('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'feature_key']);
            });
        }
    }

    /**
     * Fetch all active per-user feature and maintenance overrides.
     */
    public function userOverrides(Request $request): JsonResponse
    {
        self::ensureUserOverridesTable();
        $userId = $request->query('user_id');

        $query = DB::table('app_user_feature_overrides');
        if ($userId) {
            $query->where('user_id', $userId);
        }

        $overrides = $query->orderBy('updated_at', 'desc')->get()->map(function ($row) {
            return [
                'id' => $row->id,
                'userId' => $row->user_id,
                'userEmail' => $row->user_email,
                'userName' => $row->user_name,
                'featureKey' => $row->feature_key,
                'isEnabled' => (bool) $row->is_enabled,
                'disabledReason' => $row->disabled_reason,
                'updatedBy' => $row->updated_by,
                'updatedAt' => Carbon::parse($row->updated_at)->toIso8601String(),
            ];
        });

        return ApiResponse::success([
            'overrides' => $overrides,
            'total' => count($overrides),
        ], 'User feature overrides retrieved.');
    }

    /**
     * Toggle or set a per-user maintenance mode or feature override.
     */
    public function toggleUserOverride(Request $request): JsonResponse
    {
        self::ensureUserOverridesTable();
        $validated = $request->validate([
            'user_id' => 'required|string',
            'feature_key' => 'required|string',
            'is_enabled' => 'required|boolean',
            'disabled_reason' => 'nullable|string',
            'user_email' => 'nullable|string',
            'user_name' => 'nullable|string',
        ]);

        $user = $request->user();
        $targetUser = DB::table('users')->where('id', $validated['user_id'])->first();
        $email = $validated['user_email'] ?? $targetUser?->email;
        $name = $validated['user_name'] ?? $targetUser?->name;

        $now = Carbon::now();
        DB::table('app_user_feature_overrides')->updateOrInsert(
            [
                'user_id' => $validated['user_id'],
                'feature_key' => $validated['feature_key'],
            ],
            [
                'user_email' => $email,
                'user_name' => $name,
                'is_enabled' => $validated['is_enabled'] ? 1 : 0,
                'disabled_reason' => $validated['is_enabled'] ? null : ($validated['disabled_reason'] ?? 'Disabled by Super User'),
                'updated_by' => $user?->name ?? 'Super User',
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        // If maintenance mode is enabled (is_enabled = true for maintenance), update user session to MAINTENANCE
        if ($validated['feature_key'] === 'maintenance_mode' && $validated['is_enabled']) {
            DB::table('app_user_sessions')
                ->where('user_id', $validated['user_id'])
                ->where('status', 'ONLINE')
                ->update(['status' => 'MAINTENANCE', 'updated_at' => $now]);
        }

        return ApiResponse::success([
            'user_id' => $validated['user_id'],
            'feature_key' => $validated['feature_key'],
            'is_enabled' => (bool) $validated['is_enabled'],
            'disabled_reason' => $validated['disabled_reason'] ?? null,
            'updated_at' => $now->toIso8601String(),
        ], "Per-user override for {$validated['user_id']} updated successfully.");
    }

    /**
     * Remove a per-user override, returning the user to global defaults.
     */
    public function removeUserOverride(Request $request): JsonResponse
    {
        self::ensureUserOverridesTable();
        $userId = $request->input('user_id') ?? $request->query('user_id');
        $featureKey = $request->input('feature_key') ?? $request->query('feature_key');

        if (! $userId || ! $featureKey) {
            return ApiResponse::error('user_id and feature_key are required.', 422);
        }

        DB::table('app_user_feature_overrides')
            ->where('user_id', $userId)
            ->where('feature_key', $featureKey)
            ->delete();

        return ApiResponse::success(null, 'User override removed. User will inherit global switches.');
    }

    /**
     * Search users by keyword for selection.
     */
    public function searchUsers(Request $request): JsonResponse
    {
        $query = trim($request->query('q', ''));
        $usersQuery = DB::table('users')->where('is_deleted', 0);
        if ($query !== '') {
            $usersQuery->where(function ($q) use ($query) {
                $q->where('id', 'like', "%{$query}%")
                    ->orWhere('name', 'like', "%{$query}%")
                    ->orWhere('email', 'like', "%{$query}%")
                    ->orWhere('phone', 'like', "%{$query}%");
            });
        }

        $users = $usersQuery->limit(30)->get()->map(fn ($u) => [
            'id' => (string) $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'businessId' => $u->business_id,
            'status' => $u->status,
        ]);

        return ApiResponse::success(['users' => $users]);
    }

    /**
     * Remotely terminate a user session.
     */
    public function terminateSession(Request $request, string $sessionId): JsonResponse
    {
        $session = DB::table('app_user_sessions')->where('session_id', $sessionId)->first();
        if (! $session) {
            return ApiResponse::error('Session not found.', 404);
        }

        $now = Carbon::now();
        DB::table('app_user_sessions')
            ->where('session_id', $sessionId)
            ->update([
                'status' => 'TERMINATED',
                'logout_at' => $now,
                'updated_at' => $now,
            ]);

        if (! empty($session->user_id) && Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')
                ->where('tokenable_id', (string) $session->user_id)
                ->delete();
        }

        if (Schema::hasTable('audit_logs')) {
            try {
                app(MasterDataAuditService::class)->log(
                    'superuser_sessions',
                    $sessionId,
                    'TERMINATE',
                    null,
                    ['user_id' => $session->user_id ?? null]
                );
            } catch (\Throwable) {
            }
        }

        return ApiResponse::success([
            'session_id' => $sessionId,
            'status' => 'TERMINATED',
            'terminated_at' => $now->toIso8601String(),
        ], "Session {$sessionId} has been forcefully terminated.");
    }

    /**
     * Dispatch a push notification from the Super User control center to a user,
     * business, device token, or FCM topic.
     */
    public function sendNotification(Request $request, FcmService $fcmService, ?InAppNotificationService $inAppService = null): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => 'nullable|string',
            'business_id' => 'nullable|string',
            'device_token' => 'nullable|string|max:512',
            'topic' => 'nullable|string|max:128',
            'title' => 'required|string|max:255',
            'body' => 'required|string|max:1000',
            'category' => 'nullable|string|max:40',
            'type' => 'nullable|string|max:80',
            'data' => 'nullable|array',
        ]);

        if (
            empty($validated['user_id']) &&
            empty($validated['business_id']) &&
            empty($validated['device_token']) &&
            empty($validated['topic'])
        ) {
            return ApiResponse::error(
                'Provide user_id, business_id, device_token, or topic.',
                422,
                null,
                'VALIDATION_ERROR'
            );
        }

        try {
            $inApp = $inAppService ?? app(InAppNotificationService::class);
            $data = $validated['data'] ?? [];
            if (! empty($validated['category']) && empty($data['category'])) {
                $data['category'] = strtoupper(trim((string) $validated['category']));
            }
            if (! empty($validated['type']) && empty($data['type'])) {
                $data['type'] = trim((string) $validated['type']);
            }
            $category = ! empty($data['category']) ? (string) $data['category'] : null;

            $inAppSaved = 0;
            if (! empty($validated['device_token'])) {
                $tokenUserIds = UserDeviceToken::query()
                    ->where('token', $validated['device_token'])
                    ->pluck('user_id')
                    ->map(static fn ($id): string => (string) $id)
                    ->all();
                if ($tokenUserIds !== []) {
                    $inAppSaved = $inApp->notifyUsers($tokenUserIds, $validated['title'], $validated['body'], $data, null, $category);
                }
                $details = $fcmService->sendToTokens(
                    [$validated['device_token']],
                    $validated['title'],
                    $validated['body'],
                    $data
                );
            } elseif (! empty($validated['user_id'])) {
                $inAppSaved = $inApp->notifyUsers(
                    [(string) $validated['user_id']],
                    $validated['title'],
                    $validated['body'],
                    $data,
                    null,
                    $category
                );
                $details = $fcmService->sendToUser(
                    $validated['user_id'],
                    $validated['title'],
                    $validated['body'],
                    $data
                );
            } elseif (! empty($validated['business_id'])) {
                $inAppSaved = $inApp->notifyBusiness(
                    (string) $validated['business_id'],
                    $validated['title'],
                    $validated['body'],
                    $data,
                    $category
                );
                $details = $fcmService->sendToBusiness(
                    $validated['business_id'],
                    $validated['title'],
                    $validated['body'],
                    $data
                );
            } else {
                $inAppSaved = $inApp->notifyAllUsers(
                    $validated['title'],
                    $validated['body'],
                    $data,
                    $category ?? 'BROADCAST'
                );
                $details = $fcmService->sendToTopic(
                    $validated['topic'],
                    $validated['title'],
                    $validated['body'],
                    $data
                );
            }

            $details['in_app_saved'] = $inAppSaved;

            return ApiResponse::success($details, 'Push & in-app notification processed.');
        } catch (\Throwable $e) {
            return ApiResponse::error(
                'Failed to send push notification: '.$e->getMessage(),
                500,
                null,
                'FCM_SEND_ERROR'
            );
        }
    }

    /**
     * Get system error analytics reports for the SuperUser app.
     */
    public function systemErrors(Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 50), 1), 200);
        $status = $request->query('status');

        $query = DB::table('system_error_analytics')
            ->where('is_deleted', 0);

        if ($status && in_array(strtoupper($status), ['RESOLVED', 'UNRESOLVED', 'ACTIVE'], true)) {
            $query->where('status', strtoupper($status));
        }

        $reports = $query->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $payload = json_decode($row->payload ?? '{}', true) ?: [];

                return [
                    'id' => $row->id,
                    'status' => $row->status,
                    'businessId' => $row->business_id,
                    'businessName' => $payload['business_name'] ?? null,
                    'outletId' => $row->outlet_id,
                    'outletName' => $payload['outlet_name'] ?? null,
                    'userEmail' => $payload['user_email'] ?? null,
                    'userName' => $payload['user_name'] ?? null,
                    'pageName' => $payload['page_name'] ?? $payload['location'] ?? 'Unknown Screen',
                    'lineNumber' => $payload['line_number'] ?? null,
                    'problemSummary' => $payload['problem_summary'] ?? 'Error occurred',
                    'stackTrace' => $payload['stack_trace'] ?? null,
                    'devicePlatform' => $payload['device_platform'] ?? 'all',
                    'appVersion' => $payload['app_version'] ?? null,
                    'createdAt' => Carbon::parse($row->created_at)->toIso8601String(),
                    'timeAgo' => Carbon::parse($row->created_at)->diffForHumans(),
                ];
            });

        return ApiResponse::success([
            'errors' => $reports,
            'total' => count($reports),
            'unresolvedCount' => DB::table('system_error_analytics')->where('status', 'UNRESOLVED')->where('is_deleted', 0)->count(),
        ], 'System error analytics retrieved.');
    }

    /**
     * Resolve or dismiss a system error report.
     */
    public function resolveError(string $id): JsonResponse
    {
        $updated = DB::table('system_error_analytics')
            ->where('id', $id)
            ->update([
                'status' => 'RESOLVED',
                'updated_at' => Carbon::now(),
            ]);

        if (! $updated) {
            return ApiResponse::error('Error report not found.', 404);
        }

        return ApiResponse::success(null, 'Error marked as resolved.');
    }

    /**
     * Clear all or resolved system error logs (SuperUser only).
     */
    public function clearErrors(Request $request): JsonResponse
    {
        $scope = strtolower((string) ($request->input('scope') ?? $request->query('scope', 'all')));

        $query = DB::table('system_error_analytics')->where('is_deleted', 0);

        if ($scope === 'resolved') {
            $query->where('status', 'RESOLVED');
        } elseif ($scope === 'unresolved') {
            $query->whereIn('status', ['UNRESOLVED', 'ACTIVE']);
        }

        $count = $query->count();
        $query->update([
            'is_deleted' => 1,
            'updated_at' => Carbon::now(),
        ]);

        return ApiResponse::success([
            'cleared_count' => $count,
            'scope' => $scope,
        ], "{$count} error logs cleared successfully.");
    }

    /**
     * Delete an individual system error report.
     */
    public function deleteError(string $id): JsonResponse
    {
        $updated = DB::table('system_error_analytics')
            ->where('id', $id)
            ->update([
                'is_deleted' => 1,
                'updated_at' => Carbon::now(),
            ]);

        if (! $updated) {
            return ApiResponse::error('Error report not found.', 404);
        }

        return ApiResponse::success(null, 'Error report deleted successfully.');
    }

    /**
     * Get all user complaints across businesses for SuperUser review.
     */
    public function complaints(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $query = DB::table('user_complaints');

        if ($status && strtoupper($status) !== 'ALL') {
            $query->where('status', strtoupper($status));
        }

        $complaints = $query->orderBy('created_at', 'desc')->limit(200)->get();

        $formatted = $complaints->map(function ($c) {
            $c->timeline = $c->timeline ? json_decode($c->timeline, true) : [];
            $c->system_logs = $c->system_logs ? json_decode($c->system_logs, true) : null;

            return $c;
        });

        return ApiResponse::success([
            'complaints' => $formatted,
            'total' => $complaints->count(),
            'unresolved' => DB::table('user_complaints')->whereNotIn('status', ['RESOLVED', 'CLOSED'])->count(),
        ], 'Complaints retrieved.');
    }

    /**
     * Update complaint status and progress timeline (Amazon / Flipkart tracking).
     */
    public function updateComplaintStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:SUBMITTED,UNDER_REVIEW,IN_PROGRESS,RESOLVED,CLOSED',
            'resolution_summary' => 'nullable|string',
            'admin_notes' => 'nullable|string',
        ]);

        $complaint = DB::table('user_complaints')->where('id', $id)->first();
        if (! $complaint) {
            return ApiResponse::error('Complaint not found.', 404);
        }

        $now = Carbon::now();
        $targetStatus = strtoupper($validated['status']);
        $stages = ['SUBMITTED', 'UNDER_REVIEW', 'IN_PROGRESS', 'RESOLVED'];

        $existingTimeline = $complaint->timeline ? json_decode($complaint->timeline, true) : [];
        if (empty($existingTimeline) || count($existingTimeline) < 4) {
            $existingTimeline = [
                [
                    'stage' => 'SUBMITTED',
                    'title' => 'Complaint Raised',
                    'description' => 'Complaint submitted with ticket '.$complaint->complaint_code,
                    'timestamp' => $complaint->created_at,
                    'is_completed' => true,
                ],
                [
                    'stage' => 'UNDER_REVIEW',
                    'title' => 'Under Review',
                    'description' => 'Technical support is evaluating the details',
                    'timestamp' => null,
                    'is_completed' => false,
                ],
                [
                    'stage' => 'IN_PROGRESS',
                    'title' => 'In Progress',
                    'description' => 'Engineering team is working on the resolution',
                    'timestamp' => null,
                    'is_completed' => false,
                ],
                [
                    'stage' => 'RESOLVED',
                    'title' => 'Resolved',
                    'description' => 'Issue resolved and verified',
                    'timestamp' => null,
                    'is_completed' => false,
                ],
            ];
        }

        $targetIndex = array_search($targetStatus, $stages);
        if ($targetIndex === false) {
            $targetIndex = 3; // For CLOSED, treat as past resolved
        }

        for ($i = 0; $i < count($existingTimeline); $i++) {
            if ($i <= $targetIndex) {
                $existingTimeline[$i]['is_completed'] = true;
                if (empty($existingTimeline[$i]['timestamp'])) {
                    $existingTimeline[$i]['timestamp'] = $now->toIso8601String();
                }
                if ($i === $targetIndex && ! empty($validated['resolution_summary'])) {
                    $existingTimeline[$i]['description'] = $validated['resolution_summary'];
                }
            } else {
                $existingTimeline[$i]['is_completed'] = false;
                $existingTimeline[$i]['timestamp'] = null;
            }
        }

        $updateData = [
            'status' => $targetStatus,
            'timeline' => json_encode($existingTimeline),
            'updated_at' => $now,
        ];

        if (isset($validated['resolution_summary'])) {
            $updateData['resolution_summary'] = $validated['resolution_summary'];
        }
        if (isset($validated['admin_notes'])) {
            $updateData['admin_notes'] = $validated['admin_notes'];
        }
        if ($targetStatus === 'RESOLVED' || $targetStatus === 'CLOSED') {
            $updateData['resolved_at'] = $now;
        }

        DB::table('user_complaints')->where('id', $id)->update($updateData);

        $complaint = DB::table('user_complaints')->where('id', $id)->first();
        $complaint->timeline = $existingTimeline;

        try {
            $code = $complaint->complaint_code ?? 'CMP';
            $resNote = ! empty($validated['resolution_summary']) ? ": {$validated['resolution_summary']}" : '.';
            $stageText = match ($targetStatus) {
                'UNDER_REVIEW' => 'Under Review',
                'IN_PROGRESS' => 'In Progress',
                'RESOLVED' => 'Resolved',
                'CLOSED' => 'Closed',
                default => $targetStatus,
            };
            $targetTitle = "Support Ticket {$stageText} ({$code})";
            $targetBody = "Your ticket {$code} is now {$stageText}{$resNote}";

            if (! empty($complaint->user_id)) {
                SendFcmNotificationJob::dispatch(
                    [(string) $complaint->user_id],
                    null,
                    $targetTitle,
                    $targetBody,
                    [
                        'target_screen' => 'complaint',
                        'type' => 'complaint_status_updated',
                        'complaint_id' => (string) $complaint->id,
                        'complaint_code' => (string) $code,
                        'status' => $targetStatus,
                    ]
                );
            } elseif (! empty($complaint->business_id)) {
                SendFcmNotificationJob::dispatch(
                    null,
                    null,
                    $targetTitle,
                    $targetBody,
                    [
                        'target_screen' => 'complaint',
                        'type' => 'complaint_status_updated',
                        'complaint_id' => (string) $complaint->id,
                        'complaint_code' => (string) $code,
                        'status' => $targetStatus,
                    ],
                    (string) $complaint->business_id
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch complaint status update notification: '.$e->getMessage());
        }

        return ApiResponse::success($complaint, 'Complaint status updated.');
    }
}
