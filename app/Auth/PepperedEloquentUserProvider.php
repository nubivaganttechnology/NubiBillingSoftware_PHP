<?php

namespace App\Auth;

use App\Services\PasswordSecurityService;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Contracts\Hashing\Hasher as HasherContract;
use SensitiveParameter;

class PepperedEloquentUserProvider extends EloquentUserProvider
{
    public function __construct(
        HasherContract $hasher,
        string $model,
        private readonly ?PasswordSecurityService $passwordSecurity = null,
    ) {
        parent::__construct($hasher, $model);
    }

    public function validateCredentials(UserContract $user, #[SensitiveParameter] array $credentials): bool
    {
        $plain = $credentials['password'] ?? null;
        $hashed = $user->getAuthPassword();

        if (! is_string($plain) || $plain === '' || ! is_string($hashed) || $hashed === '') {
            return false;
        }

        return $this->passwordSecurity()->verify($plain, $hashed);
    }

    public function rehashPasswordIfRequired(UserContract $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        $plain = $credentials['password'] ?? null;
        if (! is_string($plain) || $plain === '') {
            return;
        }

        $hashed = $user->getAuthPassword();
        if (! $force) {
            if (! is_string($hashed) || $hashed === '') {
                return;
            }

            $check = $this->passwordSecurity()->verifyWithUpgradeCheck($plain, $hashed);
            if (! $check['verified'] || ! $check['needs_rehash']) {
                return;
            }
        }

        $user->forceFill([
            $user->getAuthPasswordName() => $this->passwordSecurity()->hash($plain),
        ])->save();
    }

    private function passwordSecurity(): PasswordSecurityService
    {
        return $this->passwordSecurity ?? app(PasswordSecurityService::class);
    }
}
