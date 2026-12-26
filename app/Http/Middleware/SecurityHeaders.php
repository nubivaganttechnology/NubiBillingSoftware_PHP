<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Handle an incoming request and attach defense-in-depth security headers.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->remove('X-Powered-By');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(), geolocation=()');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        if (! $response->headers->has('Content-Security-Policy')) {
            $csp = $this->resolveCsp($request);
            if ($csp !== '') {
                $response->headers->set('Content-Security-Policy', $csp);
            }
        }

        if (! $request->is('api/*') && ! $response->headers->has('Cross-Origin-Opener-Policy')) {
            $coop = $request->is('checkout/*') ? 'same-origin-allow-popups' : 'same-origin';
            $response->headers->set('Cross-Origin-Opener-Policy', $coop);
        }

        if (($request->is('api/v1/auth/*') || ($request->is('api/*') && $request->user() !== null))
            && ! $request->is('api/v1/updates/download/*')
            && ! str_contains(strtolower((string) $response->headers->get('Cache-Control', '')), 'no-store')) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }

        if ($request->isSecure()) {
            $hstsMaxAge = max(0, (int) config('security.headers.hsts_max_age', 31536000));
            $response->headers->set('Strict-Transport-Security', "max-age={$hstsMaxAge}; includeSubDomains");
        }

        return $response;
    }

    private function resolveCsp(Request $request): string
    {
        if ($request->is('api/*') || $request->is('super-admin/*')) {
            return (string) config('security.headers.csp_api', "default-src 'none'; frame-ancestors 'none'");
        }

        if ($request->is('checkout/*')) {
            return (string) config('security.headers.csp_checkout', '');
        }

        return (string) config('security.headers.csp_web', '');
    }
}
