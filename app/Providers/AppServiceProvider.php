<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $trustedProxies = config('security.trusted_proxies', '*');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            TrustProxies::at(
                str_contains($trustedProxies, ',')
                    ? array_values(array_filter(array_map('trim', explode(',', $trustedProxies))))
                    : trim($trustedProxies)
            );
        } elseif (is_array($trustedProxies) && $trustedProxies !== []) {
            TrustProxies::at($trustedProxies);
        }

        RateLimiter::for('api', function (Request $request) {
            if ($request->is('api/v1/sync/*')) {
                return Limit::perMinute(max(60, (int) config('security.rate_limits.sync_per_minute', 600)))
                    ->by(($request->user()?->id ?: 'guest').'|'.$request->ip());
            }

            return Limit::perMinute(max(10, (int) config('security.rate_limits.api_per_minute', 120)))
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('sync', function (Request $request) {
            return Limit::perMinute(max(60, (int) config('security.rate_limits.sync_per_minute', 600)))
                ->by(($request->user()?->id ?: 'guest').'|'.$request->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            $email = Str::transliterate(Str::lower(trim((string) $request->input('email', ''))));

            return [
                Limit::perMinute(max(3, (int) config('security.rate_limits.login_per_minute', 10)))
                    ->by($email.'|'.$request->ip()),
                Limit::perMinute(max(5, (int) config('security.rate_limits.login_ip_per_minute', 30)))
                    ->by((string) $request->ip()),
            ];
        });

        RateLimiter::for('register', function (Request $request) {
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(max(2, (int) config('security.rate_limits.register_per_minute', 5)))->by($ip),
                Limit::perHour(max(5, (int) config('security.rate_limits.register_per_hour', 20)))->by($ip),
            ];
        });

        RateLimiter::for('otp-send', function (Request $request) {
            $email = Str::transliterate(Str::lower(trim((string) $request->input('email', ''))));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(max(2, (int) config('security.rate_limits.otp_send_per_minute', 5)))
                    ->by($email.'|'.$ip),
                Limit::perMinute(15)->by($ip),
            ];
        });

        RateLimiter::for('otp-verify', function (Request $request) {
            $email = Str::transliterate(Str::lower(trim((string) $request->input('email', ''))));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(max(5, (int) config('security.rate_limits.otp_verify_per_minute', 10)))
                    ->by($email.'|'.$ip),
                Limit::perMinute(30)->by($ip),
            ];
        });

        RateLimiter::for('ota-check', function (Request $request) {
            return Limit::perMinute(max(10, (int) config('security.rate_limits.ota_check_per_minute', 60)))
                ->by((string) $request->ip());
        });

        RateLimiter::for('ota-download', function (Request $request) {
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(max(2, (int) config('security.rate_limits.ota_download_per_minute', 15)))->by($ip),
                Limit::perHour(max(5, (int) config('security.rate_limits.ota_download_per_hour', 60)))->by($ip),
            ];
        });

        RateLimiter::for('webhooks', function (Request $request) {
            return Limit::perMinute(max(10, (int) config('security.rate_limits.webhooks_per_minute', 120)))
                ->by((string) $request->ip());
        });

        RateLimiter::for('telemetry-chunk', function (Request $request) {
            return Limit::perMinute(max(10, (int) config('security.rate_limits.telemetry_chunk_per_minute', 120)))
                ->by(($request->user()?->id ?: 'guest').'|'.$request->ip());
        });

        RateLimiter::for('web-public', function (Request $request) {
            return Limit::perMinute(max(10, (int) config('security.rate_limits.web_public_per_minute', 60)))
                ->by((string) $request->ip());
        });
    }
}
