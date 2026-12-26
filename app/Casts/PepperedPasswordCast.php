<?php

namespace App\Casts;

use App\Services\PasswordSecurityService;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

/**
 * Ensures any plaintext password assigned directly to a User model is hashed
 * once via PasswordSecurityService, while preserving already-hashed strings.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class PepperedPasswordCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $stringValue = (string) $value;
        if (Hash::isHashed($stringValue)) {
            return $stringValue;
        }

        return app(PasswordSecurityService::class)->hash($stringValue);
    }
}
