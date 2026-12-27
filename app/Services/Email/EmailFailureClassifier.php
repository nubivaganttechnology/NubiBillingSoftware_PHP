<?php

namespace App\Services\Email;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * Classifies SMTP submission exceptions strictly from reliable transport evidence.
 * Arbitrary non-transport exceptions are treated conservatively as OUTCOME_AMBIGUOUS
 * and NEVER trigger automatic retries or fabricated SMTP response codes.
 */
class EmailFailureClassifier
{
    public const OUTCOME_TEMP_FAILURE = 'TEMP_FAILURE';

    public const OUTCOME_PERM_FAILURE = 'PERM_FAILURE';

    public const OUTCOME_AMBIGUOUS = 'AMBIGUOUS_OUTCOME';

    public const OUTCOME_AUTH_FAILURE = 'AUTH_FAILURE';

    /**
     * @return array{
     *   outcome: string,
     *   smtp_code: ?string,
     *   enhanced_code: ?string,
     *   retry_eligible: bool,
     *   is_critical: bool,
     *   summary: string,
     * }
     */
    public function classify(Throwable $exception, bool $redactOtpDigits = false): array
    {
        $rawMessage = $exception->getMessage();
        $codeInt = (int) $exception->getCode();
        $lower = strtolower($rawMessage);
        $sanitized = EmailSanitizer::sanitizeErrorSummary($rawMessage, $redactOtpDigits) ?: 'SMTP submission failed';

        // 1. Local RFC validation error before SMTP submission ever starts
        if ($exception instanceof RfcComplianceException) {
            return [
                'outcome' => self::OUTCOME_PERM_FAILURE,
                'smtp_code' => null,
                'enhanced_code' => null,
                'retry_eligible' => false,
                'is_critical' => false,
                'summary' => $sanitized,
            ];
        }

        // 2. Require reliable Symfony Mailer transport evidence; never infer definitive failure from arbitrary exceptions
        if (! $exception instanceof TransportExceptionInterface) {
            return [
                'outcome' => self::OUTCOME_AMBIGUOUS,
                'smtp_code' => null,
                'enhanced_code' => null,
                'retry_eligible' => false,
                'is_critical' => true,
                'summary' => $sanitized,
            ];
        }

        $smtpCode = $this->extractSmtpCode($rawMessage, $codeInt);
        $enhancedCode = $this->extractEnhancedCode($rawMessage);

        // 3. Ambiguous post-DATA / socket drop / read timeout (message may already have been accepted)
        if ($this->isAmbiguousOutcome($lower)) {
            return [
                'outcome' => self::OUTCOME_AMBIGUOUS,
                'smtp_code' => $smtpCode,
                'enhanced_code' => $enhancedCode,
                'retry_eligible' => false,
                'is_critical' => true,
                'summary' => $sanitized,
            ];
        }

        // 4. Authentication errors (only from actual transport layer; never fabricate code 535)
        if ($smtpCode === '535' || $smtpCode === '534' || str_contains($lower, 'authentication failed')
            || str_contains($lower, 'failed to authenticate') || str_contains($lower, 'username and password not accepted')) {
            return [
                'outcome' => self::OUTCOME_AUTH_FAILURE,
                'smtp_code' => $smtpCode,
                'enhanced_code' => $enhancedCode,
                'retry_eligible' => false,
                'is_critical' => true,
                'summary' => $sanitized,
            ];
        }

        // 5. Explicit 5xx / 5.x.x permanent transport rejection
        if (($smtpCode !== null && str_starts_with($smtpCode, '5'))
            || ($enhancedCode !== null && str_starts_with($enhancedCode, '5.'))) {
            return [
                'outcome' => self::OUTCOME_PERM_FAILURE,
                'smtp_code' => $smtpCode,
                'enhanced_code' => $enhancedCode,
                'retry_eligible' => false,
                'is_critical' => false,
                'summary' => $sanitized,
            ];
        }

        // 6. Explicit 4xx / 4.x.x or confirmed pre-DATA connection refusal
        if (($smtpCode !== null && str_starts_with($smtpCode, '4'))
            || ($enhancedCode !== null && str_starts_with($enhancedCode, '4.'))
            || str_contains($lower, 'connection could not be established')
            || str_contains($lower, 'connection refused')
            || str_contains($lower, 'could not resolve host')
            || str_contains($lower, 'name or service not known')) {
            return [
                'outcome' => self::OUTCOME_TEMP_FAILURE,
                'smtp_code' => $smtpCode,
                'enhanced_code' => $enhancedCode,
                'retry_eligible' => true,
                'is_critical' => false,
                'summary' => $sanitized,
            ];
        }

        // 7. Unknown transport outcome -> treat conservatively as AMBIGUOUS (never auto-retry)
        return [
            'outcome' => self::OUTCOME_AMBIGUOUS,
            'smtp_code' => $smtpCode,
            'enhanced_code' => $enhancedCode,
            'retry_eligible' => false,
            'is_critical' => true,
            'summary' => $sanitized,
        ];
    }

    private function isAmbiguousOutcome(string $lower): bool
    {
        if (str_contains($lower, 'connection could not be established') || str_contains($lower, 'connection refused')) {
            return false;
        }

        return (str_contains($lower, 'data') && (str_contains($lower, 'timeout') || str_contains($lower, 'timed out') || str_contains($lower, 'closed') || str_contains($lower, 'eof')))
            || str_contains($lower, 'response code 250')
            || str_contains($lower, 'stream closed unexpectedly')
            || str_contains($lower, 'connection closed unexpectedly')
            || str_contains($lower, 'unexpected end of file')
            || str_contains($lower, 'reading from socket');
    }

    private function extractSmtpCode(string $message, int $codeInt): ?string
    {
        if ($codeInt >= 400 && $codeInt <= 599) {
            return (string) $codeInt;
        }

        if (preg_match('/(?:response code|expected response code|code)\s+"?([45]\d{2})"?/i', $message, $m)) {
            return $m[1];
        }

        if (preg_match('/\b([45]\d{2})\s+[245]\.\d{1,3}\.\d{1,3}\b/', $message, $m)) {
            return $m[1];
        }

        if (preg_match('/\b([45]\d{2})[-\s]/', $message, $m)) {
            return $m[1];
        }

        return null;
    }

    private function extractEnhancedCode(string $message): ?string
    {
        if (preg_match('/\b([245]\.\d{1,3}\.\d{1,3})\b/', $message, $m)) {
            return $m[1];
        }

        return null;
    }
}
