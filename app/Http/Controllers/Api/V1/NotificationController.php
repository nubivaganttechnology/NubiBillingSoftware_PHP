<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class NotificationController extends Controller
{
    /**
     * List in-app notifications for the authenticated user along with unread count.
     */
    public function index(Request $request): JsonResponse
    {
        if (! Schema::hasTable('user_notifications')) {
            return ApiResponse::success([
                'notifications' => [],
                'unread_count' => 0,
            ], 'Notifications retrieved.');
        }

        $user = $request->user();
        $limit = min(max((int) $request->query('limit', 50), 1), 100);
        $category = strtoupper(trim((string) $request->query('category', '')));
        $unreadOnly = filter_var($request->query('unread_only', false), FILTER_VALIDATE_BOOLEAN);

        $query = UserNotification::query()
            ->where('user_id', (string) $user->id);

        if ($category !== '' && $category !== 'ALL') {
            $query->where('category', $category);
        }

        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        $rows = $query
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(static fn (UserNotification $n): array => $n->toApiArray())
            ->values()
            ->all();

        $unreadCount = UserNotification::query()
            ->where('user_id', (string) $user->id)
            ->whereNull('read_at')
            ->count();

        return ApiResponse::success([
            'notifications' => $rows,
            'unread_count' => $unreadCount,
        ], 'Notifications retrieved.');
    }

    /**
     * Return unread notification badge count for the authenticated user.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        if (! Schema::hasTable('user_notifications')) {
            return ApiResponse::success(['unread_count' => 0]);
        }

        $count = UserNotification::query()
            ->where('user_id', (string) $request->user()->id)
            ->whereNull('read_at')
            ->count();

        return ApiResponse::success(['unread_count' => $count]);
    }

    /**
     * Mark a single notification owned by the authenticated user as read.
     */
    public function markRead(Request $request, string $id): JsonResponse
    {
        if (! Schema::hasTable('user_notifications')) {
            return ApiResponse::success(['updated' => false]);
        }

        $notification = UserNotification::query()
            ->where('id', $id)
            ->where('user_id', (string) $request->user()->id)
            ->first();

        if (! $notification) {
            return ApiResponse::error('Notification not found.', 404, null, 'NOT_FOUND');
        }

        if ($notification->read_at === null) {
            $notification->read_at = now();
            $notification->save();
        }

        return ApiResponse::success([
            'notification' => $notification->toApiArray(),
        ], 'Notification marked as read.');
    }

    /**
     * Mark all unread notifications for the authenticated user as read.
     */
    public function markAllRead(Request $request): JsonResponse
    {
        if (! Schema::hasTable('user_notifications')) {
            return ApiResponse::success(['marked_count' => 0]);
        }

        $markedCount = UserNotification::query()
            ->where('user_id', (string) $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ApiResponse::success([
            'marked_count' => $markedCount,
        ], 'All notifications marked as read.');
    }
}
