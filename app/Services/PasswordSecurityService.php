<?php

namespace App\Services;

use Illuminate\Support\Facades\Hash;
use RuntimeException;

class PasswordSecurityService
{
    /**
     * Hash a plaintext password using HMAC-SHA256 peppering (when configured)
     * followed by the configured password hashing driver (bcrypt or argon2id).
     */
    public function hash(string $plainPassword): string
    {
        $pepper = $this->activePepper();

        if ($pepper === '') {
            $this->assertPepperAllowedToBeEmpty();

            return Hash::driver($this->resolveDriver())->make($plainPassword);
        }

        return Hash::driver($this->resolveDriver())->make(
            $this->preHash($plainPassword, $pepper)
        );
    }

    /**
     * Verify a plaintext password against a stored hash.
     */
    public function verify(string $plainPassword, ?string $storedHash): bool
    {
        return $this->verifyWithUpgradeCheck($plainPassword, $storedHash)['verified'];
    }

    /**
     * Verify a plaintext password against active pepper, rotated previous peppers,
     * and optional legacy unpeppered hashes, indicating whether the stored hash
     * should be lazily upgraded on login.
     *
     * @return array{verified: bool, needs_rehash: bool}
     */
    public function verifyWithUpgradeCheck(string $plainPassword, ?string $storedHash): array
    {
        if ($storedHash === null || $storedHash === '') {
            return ['verified' => false, 'needs_rehash' => false];
        }

        $activePepper = $this->activePepper();
        if ($activePepper === '') {
            $this->assertPepperAllowedToBeEmpty();

            if ($this->checkHash($plainPassword, $storedHash)) {
                return [
                    'verified' => true,
                    'needs_rehash' => $this->needsRehash($storedHash),
                ];
            }

            foreach ($this->previousPeppers('') as $previousPepper) {
                if ($this->checkHash($this->preHash($plainPassword, $previousPepper), $storedHash)) {
                    return ['verified' => true, 'needs_rehash' => true];
                }
            }

            return ['verified' => false, 'needs_rehash' => false];
        }

        if ($this->checkHash($this->preHash($plainPassword, $activePepper), $storedHash)) {
            return [
                'verified' => true,
                'needs_rehash' => $this->needsRehash($storedHash),
            ];
        }

        foreach ($this->previousPeppers($activePepper) as $previousPepper) {
            if ($this->checkHash($this->preHash($plainPassword, $previousPepper), $storedHash)) {
                return ['verified' => true, 'needs_rehash' => true];
            }
        }

        if ($this->allowLegacyUnpepperedFallback() && $this->checkHash($plainPassword, $storedHash)) {
            return ['verified' => true, 'needs_rehash' => true];
        }

        return ['verified' => false, 'needs_rehash' => false];
    }

    /**
     * Determine whether an existing hash needs rehashing under the current driver/cost.
     */
    public function needsRehash(string $storedHash): bool
    {
        return Hash::driver($this->resolveDriver())->needsRehash($storedHash);
    }

    private function checkHash(string $candidate, string $storedHash): bool
    {
        $algo = Hash::info($storedHash)['algoName'] ?? null;

        return match ($algo) {
            'bcrypt' => Hash::driver('bcrypt')->check($candidate, $storedHash),
            'argon2id' => Hash::driver('argon2id')->check($candidate, $storedHash),
            'argon2i' => Hash::driver('argon')->check($candidate, $storedHash),
            default => password_verify($candidate, $storedHash),
        };
    }

    /**
     * Pre-hash with HMAC-SHA256 and base64-encode (44 ASCII bytes) so Bcrypt's
     * 72-byte limit never truncates long passwords or the server-side pepper.
     */
    private function preHash(string $plainPassword, string $pepper): string
    {
        return base64_encode(hash_hmac('sha256', $plainPassword, $pepper, true));
    }

    private function activePepper(): string
    {
        return trim((string) config('security.password.pepper', ''));
    }

    /**
     * @return list<string>
     */
    private function previousPeppers(string $activePepper): array
    {
        $configured = config('security.password.previous_peppers', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        if (! is_array($configured)) {
            return [];
        }

        $result = [];
        foreach ($configured as $candidate) {
            $trimmed = trim((string) $candidate);
            if ($trimmed === '') {
                continue;
            }
            if ($activePepper !== '' && hash_equals($activePepper, $trimmed)) {
                continue;
            }
            $result[] = $trimmed;
        }

        return array_values(array_unique($result));
    }

    private function allowLegacyUnpepperedFallback(): bool
    {
        return (bool) config('security.password.allow_legacy_unpeppered_fallback', true);
    }

    private function assertPepperAllowedToBeEmpty(): void
    {
        $isProduction = app()->isProduction()
            || strtolower((string) config('app.env', '')) === 'production';

        if ($isProduction && (bool) config('security.password.require_pepper_in_production', true)) {
            throw new RuntimeException('AUTH_PASSWORD_PEPPER must be configured in production.');
        }
    }

    private function resolveDriver(): string
    {
        $configured = strtolower(trim((string) config('security.password.driver', config('hashing.driver', 'bcrypt'))));
        if ($configured === 'argon2id' && defined('PASSWORD_ARGON2ID')) {
            return 'argon2id';
        }

        return 'bcrypt';
    }
}
