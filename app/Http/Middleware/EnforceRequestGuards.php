<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class EnforceRequestGuards
{
    /**
     * Enforce early request-level DDoS, payload-size, HTTP-method, and IP-block guards.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $clientIp = (string) $request->ip();

        if ($this->isBlockedIp($clientIp)) {
            return $this->deny(
                $request,
                'Access denied from your IP address.',
                403,
                'IP_BLOCKED'
            );
        }

        if (in_array(strtoupper($request->getMethod()), ['TRACE', 'TRACK'], true)) {
            return $this->deny(
                $request,
                'HTTP method not allowed.',
                405,
                'METHOD_NOT_ALLOWED'
            );
        }

        $maxUriLength = max(256, (int) config('security.request_guards.max_uri_length', 2048));
        if (strlen($request->getRequestUri()) > $maxUriLength) {
            return $this->deny(
                $request,
                'Request URI exceeds maximum allowed length.',
                414,
                'URI_TOO_LONG'
            );
        }

        $maxBodyBytes = $this->resolveMaxBodyBytes($request);
        $contentLength = (int) $request->header('Content-Length', 0);

        if ($contentLength > $maxBodyBytes) {
            return $this->deny(
                $request,
                'Request payload exceeds maximum allowed size.',
                413,
                'PAYLOAD_TOO_LARGE'
            );
        }

        if ($contentLength === 0 && $this->isJsonRequest($request)) {
            $rawLength = strlen((string) $request->getContent());
            if ($rawLength > $maxBodyBytes) {
                return $this->deny(
                    $request,
                    'Request payload exceeds maximum allowed size.',
                    413,
                    'PAYLOAD_TOO_LARGE'
                );
            }
        }

        return $next($request);
    }

    private function isBlockedIp(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        $staticBlocked = config('security.blocked_ips', []);
        if (is_array($staticBlocked) && in_array($ip, $staticBlocked, true)) {
            return true;
        }

        return (bool) Cache::get('security:blocked_ip:'.$ip, false);
    }

    private function resolveMaxBodyBytes(Request $request): int
    {
        if ($request->is('api/v1/superuser/releases*')
            || $request->is('api/v1/superuser/data-transfer*')
            || $request->is('api/v1/telemetry/local-sql-chunk*')) {
            return max(1024, (int) config('security.request_guards.max_large_upload_bytes', 512 * 1024 * 1024));
        }

        if ($this->isJsonRequest($request)) {
            return max(1024, (int) config('security.request_guards.max_json_body_bytes', 10 * 1024 * 1024));
        }

        return max(1024, (int) config('security.request_guards.max_default_body_bytes', 25 * 1024 * 1024));
    }

    private function isJsonRequest(Request $request): bool
    {
        return $request->isJson()
            || str_contains(strtolower((string) $request->header('Content-Type', '')), 'application/json');
    }

    private function deny(Request $request, string $message, int $status, string $code): Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return ApiResponse::error($message, $status, null, $code);
        }

        abort($status, $message);
    }
}
