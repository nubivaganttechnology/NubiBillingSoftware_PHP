<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces platform-level SuperUser authorization (excluding ordinary ADMIN roles)
 * for sensitive global subscription, signing-key, refund, and gateway endpoints.
 */
class EnsurePlatformSuperUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return ApiResponse::error('Unauthenticated.', 401, null, 'UNAUTHORIZED');
        }

        if (! $user->isPlatformSuperUser()) {
            return ApiResponse::error(
                'Platform SuperUser privileges are required for this operation.',
                403,
                null,
                'FORBIDDEN'
            );
        }

        return $next($request);
    }
}
