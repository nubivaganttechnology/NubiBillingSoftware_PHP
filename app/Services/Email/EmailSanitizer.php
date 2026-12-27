<?php

namespace App\Services\Email;

use Illuminate\Support\Str;

/**
 * Sanitizes email headers, diagnostic messages, SMTP/IMAP errors, and log metadata
 * to prevent CRLF injection, credential leaks, path disclosure, and OTP persistence.
 */
final class EmailSanitizer
{
    public static function sanitizeHeaderValue(string $value, int $maxLength = 255): string
    {
        $clean = str_replace(["\r", "\n", "\0"], '', trim($value));

        return Str::limit($clean, $maxLength, '');
    }

    public static function normalizeEmail(string $email): string
    {
        $clean = strtolower(trim($email));
        $clean = trim($clean, " \t\n\r\0\x0B<>\"'");

        return $clean;
    }

    public static function hashEmail(string $email): string
    {
        return hash('sha256', self::normalizeEmail($email));
    }

    public static function normalizeMessageId(?string $messageId): ?string
    {
        if ($messageId === null) {
            return null;
        }

        $clean = strtolower(trim($messageId));
        $clean = trim($clean, " \t\n\r\0\x0B<>");

        if ($clean === '') {
            return null;
        }

        return Str::limit(str_replace(["\r", "\n", "\0"], '', $clean), 255, '');
    }

    public static function sanitizeErrorSummary(?string $message, bool $redactOtpDigits = false, int $maxLength = 500): ?string
    {
        if ($message === null) {
            return null;
        }

        $clean = str_replace(["\r", "\n", "\0"], ' ', trim($message));
        if ($clean === '') {
            return null;
        }

        $patterns = [
            '/(AUTH\s+(?:PLAIN|LOGIN|XOAUTH2)\s+)[A-Za-z0-9+\/=._-]+/i' => '$1[REDACTED]',
            '/(LOGIN\s+\S+\s+)\S+/i' => '$1[REDACTED]',
            '/(password|passwd|secret|token|api[_-]?key|authorization)\s*[:=]\s*\S+/i' => '$1=[REDACTED]',
            '/Bearer\s+[A-Za-z0-9\-._~+\/=]+/i' => 'Bearer [REDACTED]',
            '/\/(?:home|var|usr|opt|Users|etc)\/[^\s:,;"\')]+/' => '[PATH]',
            '/[A-Za-z]:\\\\[^\s:,;"\')]+/' => '[PATH]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $clean = preg_replace($pattern, $replacement, $clean) ?? $clean;
        }

        if ($redactOtpDigits) {
            $clean = preg_replace('/\b\d{4,8}\b/', '[CODE]', $clean) ?? $clean;
        }

        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;

        return Str::limit(trim($clean), $maxLength, '');
    }

    public static function safeSubjectForStorage(string $subject, bool $containsSensitiveSecret): string
    {
        $clean = self::sanitizeHeaderValue($subject, 255);

        if ($containsSensitiveSecret) {
            return preg_replace('/\b\d{4,8}\b/', '[CODE]', $clean) ?? 'Verification Email';
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    public static function sanitizeMetadata(?array $metadata, bool $redactOtpDigits = false): ?array
    {
        if ($metadata === null) {
            return null;
        }

        $sensitiveKeys = ['password', 'passwd', 'secret', 'token', 'otp', 'code', 'code_hash', 'authorization', 'raw_body', 'html', 'body'];
        $out = [];

        foreach ($metadata as $key => $value) {
            $keyLower = strtolower((string) $key);
            if (in_array($keyLower, $sensitiveKeys, true)) {
                $out[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $out[$key] = self::sanitizeMetadata($value, $redactOtpDigits);
            } elseif (is_string($value)) {
                $out[$key] = self::sanitizeErrorSummary($value, $redactOtpDigits, 500);
            } elseif (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
