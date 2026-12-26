<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TurnstileService
{
    /**
     * Verify a Cloudflare Turnstile challenge token when Turnstile enforcement is enabled.
     */
    public function verify(Request $request): bool
    {
        if (! (bool) config('security.turnstile.enabled', false)) {
            return true;
        }

        $secretKey = trim((string) config('security.turnstile.secret_key', ''));
        if ($secretKey === '') {
            return true;
        }

        $token = trim((string) (
            $request->input('turnstile_token')
            ?? $request->input('cf-turnstile-response')
            ?? $request->header('X-Turnstile-Token')
            ?? ''
        ));

        if ($token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(max(1, (int) config('security.turnstile.timeout_seconds', 5)))
                ->post((string) config('security.turnstile.verify_url'), [
                    'secret' => $secretKey,
                    'response' => $token,
                    'remoteip' => (string) $request->ip(),
                ]);

            return $response->successful() && (bool) $response->json('success', false);
        } catch (\Throwable $e) {
            Log::warning('Turnstile verification request failed: '.$e->getMessage());

            return false;
        }
    }
}
