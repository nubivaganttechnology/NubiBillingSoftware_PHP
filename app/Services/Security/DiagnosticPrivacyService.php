<?php

namespace App\Services\Security;

class DiagnosticPrivacyService
{
    private const SENSITIVE_TABLES = [
        'personal_access_tokens',
        'password_reset_tokens',
        'email_otps',
        'email_mailboxes',
        'email_messages',
        'email_recipients',
        'email_delivery_events',
        'email_imap_processed_messages',
        'email_audit_logs',
        'sessions',
        'face_vault',
        'face_vault_entries',
        'face_templates',
        'security_audit',
        'app_secrets',
    ];

    private const PII_NAME_TABLES = [
        'customers',
        'local_customers',
        'suppliers',
        'local_suppliers',
        'employees',
        'local_employees',
        'users',
        'local_users',
    ];

    private const SAFE_COUNT_KEYS = [
        'attemptcount',
        'attempt_count',
        'retry_count',
        'total_rows',
        'total_chunks',
        'total_tables',
        'pending_count',
        'pendingoutboxcount',
        'unresolvedconflictscount',
        'row_count',
        'count',
        'localrevision',
        'local_revision',
        'resolved',
        'version',
    ];

    private const SENSITIVE_KEY_MARKERS = [
        'password',
        'passwd',
        'secret',
        'token',
        'authorization',
        'api_key',
        'apikey',
        'private_key',
        'cipher',
        'salt',
        'hash',
        'otp',
        'pin',
        'mpin',
        'aadhaar',
        'pan_no',
        'pan_number',
        'voter',
        'passport',
        'biometric',
        'embedding',
        'face_descriptor',
        'recovery_key',
        'backup_key',
        'number_encrypted',
        'email',
        'phone',
        'mobile',
        'contact',
        'address',
        'street',
        'pincode',
        'postal',
        'customer_name',
        'customername',
        'party_name',
        'partyname',
        'supplier_name',
        'suppliername',
        'employee_name',
        'employeename',
        'owner_name',
        'ownername',
        'user_name',
        'username',
        'fullname',
        'full_name',
        'recipient_name',
        'gstin',
        'gst_no',
        'upi',
        'bank_account',
        'ifsc',
        'account_number',
        'ip_address',
        'amount',
        'total',
        'subtotal',
        'grand_total',
        'grandtotal',
        'paid',
        'due',
        'balance',
        'credit_limit',
        'creditlimit',
        'salary',
        'wage',
        'net_pay',
        'netpay',
        'gross_pay',
        'grosspay',
        'price',
        'rate',
        'mrp',
        'cost',
        'discount',
        'tax_amount',
        'taxamount',
        'cgst',
        'sgst',
        'igst',
        'cess',
        'profit',
        'revenue',
        'opening_balance',
    ];

    public static function isValidSessionId(string $sessionId): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{4,128}$/', $sessionId);
    }

    public static function isSensitiveTable(string $table): bool
    {
        $lower = strtolower(trim($table));
        if (in_array($lower, self::SENSITIVE_TABLES, true)) {
            return true;
        }

        foreach (['face_vault', 'biometric', 'credential', 'recovery_key', 'encryption_key', 'keystore', 'secret_key', 'auth_token'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    public static function isSensitiveKey(string $key, ?string $tableName = null): bool
    {
        $kl = strtolower(trim($key));
        if (in_array($kl, self::SAFE_COUNT_KEYS, true)) {
            return false;
        }

        if ($tableName !== null) {
            $tl = strtolower(trim($tableName));
            if (in_array($tl, self::PII_NAME_TABLES, true)
                && in_array($kl, ['name', 'displayname', 'display_name', 'alias'], true)) {
                return true;
            }
        }

        foreach (self::SENSITIVE_KEY_MARKERS as $marker) {
            if (str_contains($kl, $marker)) {
                return true;
            }
        }

        return false;
    }

    public static function sanitizeText(?string $raw, int $maxLength = 1500): ?string
    {
        if ($raw === null) {
            return null;
        }

        $out = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i', '$1 [redacted]', $raw) ?? $raw;
        $out = preg_replace('/\b(token|password|passwd|secret|api_key|apikey|authorization)\s*[:=]\s*[^\s&",\']+/i', '$1=[redacted]', $out) ?? $out;
        $out = preg_replace('/\b(?:mysql|postgres|postgresql|sqlite|mongodb):\/\/[^\s"\']+/i', '[redacted-dsn]', $out) ?? $out;
        $out = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[redacted-email]', $out) ?? $out;
        $out = preg_replace('/[A-Za-z]:\\\\Users\\\\[^\\\\\/\s]+/i', 'C:\\Users\\[user]', $out) ?? $out;
        $out = preg_replace('/\/(Users|home)\/[^\/\s]+/', '/$1/[user]', $out) ?? $out;
        $out = preg_replace('/(?<![A-Za-z0-9-])(?:\+?\d[\d\s-]{8,13}\d)(?![\d-])/', '[redacted-phone]', $out) ?? $out;

        if (strlen($out) > $maxLength) {
            return substr($out, 0, $maxLength).'...[truncated]';
        }

        return $out;
    }

    public static function sanitizeStackTrace(?string $trace, int $maxFrames = 8): ?string
    {
        if ($trace === null || trim($trace) === '') {
            return null;
        }

        $lines = preg_split('/\r?\n/', $trace) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trimmed = rtrim($line);
            if ($trimmed === '') {
                continue;
            }
            $kept[] = self::sanitizeText($trimmed, 300);
            if (count($kept) >= $maxFrames) {
                break;
            }
        }

        return $kept === [] ? null : implode("\n", $kept);
    }

    public static function redactValue(mixed $value, ?string $keyHint = null, ?string $tableName = null): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        if (is_array($value)) {
            if ($keyHint !== null && count($value) === 1
                && (array_key_exists('stringValue', $value) || array_key_exists('integerValue', $value) || array_key_exists('doubleValue', $value))) {
                if (self::isSensitiveKey($keyHint, $tableName)) {
                    return ['stringValue' => '[REDACTED]'];
                }
            }

            $result = [];
            foreach ($value as $k => $v) {
                $ks = (string) $k;
                $kl = strtolower($ks);
                if ($kl === 'dbpath' || $kl === 'db_path') {
                    $result[$ks] = $v === null ? null : self::sanitizeText((string) $v, 400);
                } elseif ($kl === 'stack_trace' || $kl === 'stacktrace') {
                    $result[$ks] = self::sanitizeStackTrace(is_string($v) ? $v : null);
                } elseif (self::isSensitiveKey($ks, $tableName)) {
                    $result[$ks] = '[REDACTED]';
                } else {
                    $result[$ks] = self::redactValue($v, $ks, $tableName);
                }
            }

            return $result;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ((str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}'))
                || (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'))) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    return json_encode(
                        self::redactValue($decoded, $keyHint, $tableName),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    );
                }
            }

            if ($keyHint !== null && self::isSensitiveKey($keyHint, $tableName)) {
                return '[REDACTED]';
            }

            return self::sanitizeText($value);
        }

        return $value;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function redactRows(array $rows, ?string $tableName = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            $redacted = self::redactValue($row, null, $tableName);
            if (is_array($redacted)) {
                $out[] = $redacted;
            }
        }

        return $out;
    }
}
