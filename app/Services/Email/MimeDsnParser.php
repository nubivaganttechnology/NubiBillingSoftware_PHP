<?php

namespace App\Services\Email;

/**
 * Parses RFC 3464 Delivery Status Notifications (multipart/report, message/delivery-status,
 * message/rfc822 / text/rfc822-headers) and common vendor NDR formats without extra dependencies.
 */
class MimeDsnParser
{
    public const AUTH_TRUSTED_PASS = 'TRUSTED_PASS';

    public const AUTH_TRUSTED_FAIL = 'TRUSTED_FAIL';

    public const AUTH_UNVERIFIED = 'UNVERIFIED';

    /**
     * @return array{
     *   is_dsn: bool,
     *   is_structured_dsn: bool,
     *   classification: string,
     *   inbound_message_id: ?string,
     *   original_message_id: ?string,
     *   tracking_id: ?string,
     *   auth_status: string,
     *   authserv_id: ?string,
     *   reports: list<array{
     *     action: ?string,
     *     status: ?string,
     *     final_recipient: ?string,
     *     original_recipient: ?string,
     *     remote_mta: ?string,
     *     diagnostic_code: ?string,
     *     severity: string,
     *   }>,
     * }
     */
    public function parse(string $rawMime): array
    {
        $trackingHeader = (string) config('mail.monitoring.tracking_header', 'X-NubiBill-Tracking-Id');

        [$topHeaderRaw, $topBody] = $this->splitHeaderAndBody($rawMime);
        $topHeaders = $this->parseHeaders($topHeaderRaw);
        $topHeaderList = $this->parseHeaderList($topHeaderRaw);
        $authEvaluation = $this->evaluateTrustedAuthenticationResults($topHeaderList['authentication-results'] ?? []);

        $inboundMsgId = EmailSanitizer::normalizeMessageId($topHeaders['message-id'] ?? null);
        $contentType = strtolower((string) ($topHeaders['content-type'] ?? ''));
        $subject = strtolower((string) ($topHeaders['subject'] ?? ''));
        $from = strtolower((string) ($topHeaders['from'] ?? ''));
        $autoSubmitted = strtolower((string) ($topHeaders['auto-submitted'] ?? ''));

        $dsnBlocks = [];
        $embeddedHeaderTexts = [];

        if (str_contains($contentType, 'multipart/')) {
            $this->collectMimeParts($topHeaders, $topBody, $dsnBlocks, $embeddedHeaderTexts, 0);
        } elseif (str_contains($contentType, 'message/delivery-status')) {
            $dsnBlocks[] = $topBody;
        }

        $reports = [];
        foreach ($dsnBlocks as $block) {
            foreach ($this->parseDeliveryStatusBlock($block) as $entry) {
                $reports[] = $entry;
            }
        }

        // Extract original Message-ID & Tracking-ID from embedded original message headers first
        $originalMessageId = null;
        $trackingId = null;

        foreach ($embeddedHeaderTexts as $rawOriginalHeaders) {
            $parsed = $this->parseHeaders($rawOriginalHeaders);
            if ($trackingId === null && isset($parsed[strtolower($trackingHeader)])) {
                $trackingId = $this->sanitizeTrackingId($parsed[strtolower($trackingHeader)]);
            }
            if ($originalMessageId === null && isset($parsed['message-id'])) {
                $originalMessageId = EmailSanitizer::normalizeMessageId($parsed['message-id']);
            }
        }

        // Fallback: inspect In-Reply-To / References on the bounce message itself
        if ($originalMessageId === null) {
            $replyRef = $topHeaders['in-reply-to'] ?? $topHeaders['references'] ?? null;
            if (is_string($replyRef) && preg_match('/<([^>]+)>/', $replyRef, $m)) {
                $originalMessageId = EmailSanitizer::normalizeMessageId($m[1]);
            }
        }

        // Fallback: extract X-NubiBill-Tracking-Id from raw body text if relay stripped multipart headers
        if ($trackingId === null && preg_match('/'.preg_quote($trackingHeader, '/').'\s*:\s*(nb-[a-z0-9]+)/i', $rawMime, $m)) {
            $trackingId = strtolower($m[1]);
        }

        $looksLikeNdr = $reports !== []
            || str_contains($contentType, 'report-type=delivery-status')
            || str_contains($subject, 'undelivered mail')
            || str_contains($subject, 'delivery status notification')
            || str_contains($subject, 'mail delivery failed')
            || str_contains($subject, 'undeliverable')
            || str_contains($subject, 'returned mail')
            || str_contains($from, 'mailer-daemon')
            || str_contains($from, 'postmaster@')
            || str_contains($autoSubmitted, 'auto-replied');

        if (! $looksLikeNdr) {
            return [
                'is_dsn' => false,
                'is_structured_dsn' => false,
                'classification' => 'NON_DSN',
                'inbound_message_id' => $inboundMsgId,
                'original_message_id' => null,
                'tracking_id' => null,
                'auth_status' => $authEvaluation['status'],
                'authserv_id' => $authEvaluation['authserv_id'],
                'reports' => [],
            ];
        }

        $isStructuredDsn = $reports !== [];

        // Non-RFC3464 vendor fallback: synthesize a report for manual review ONLY (never auto-mutates status)
        if (! $isStructuredDsn) {
            $fallback = $this->parseFallbackPlainNdr($topBody);
            if ($fallback !== null) {
                $reports[] = $fallback;
            }
        }

        $classification = $this->classifyReports($reports);

        return [
            'is_dsn' => true,
            'is_structured_dsn' => $isStructuredDsn,
            'classification' => $classification,
            'inbound_message_id' => $inboundMsgId,
            'original_message_id' => $originalMessageId,
            'tracking_id' => $trackingId,
            'auth_status' => $authEvaluation['status'],
            'authserv_id' => $authEvaluation['authserv_id'],
            'reports' => $reports,
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $dsnBlocks
     * @param  list<string>  $embeddedHeaderTexts
     */
    private function collectMimeParts(
        array $headers,
        string $body,
        array &$dsnBlocks,
        array &$embeddedHeaderTexts,
        int $depth,
    ): void {
        if ($depth > 5) {
            return;
        }

        $contentType = (string) ($headers['content-type'] ?? '');
        $boundary = $this->extractBoundary($contentType);
        if ($boundary === null) {
            return;
        }

        $parts = $this->splitMultipart($body, $boundary);
        foreach ($parts as $partRaw) {
            [$partHeaderRaw, $partBody] = $this->splitHeaderAndBody($partRaw);
            $partHeaders = $this->parseHeaders($partHeaderRaw);
            $partType = strtolower((string) ($partHeaders['content-type'] ?? 'text/plain'));
            $encoding = strtolower(trim((string) ($partHeaders['content-transfer-encoding'] ?? '')));
            $decodedBody = $this->decodeTransferEncoding($partBody, $encoding);

            if (str_contains($partType, 'message/delivery-status') || str_contains($partType, 'message/global-delivery-status')) {
                $dsnBlocks[] = $decodedBody;
            } elseif (str_contains($partType, 'text/rfc822-headers') || str_contains($partType, 'message/rfc822') || str_contains($partType, 'message/global-headers')) {
                [$origHeaderRaw] = $this->splitHeaderAndBody($decodedBody);
                $embeddedHeaderTexts[] = $origHeaderRaw !== '' ? $origHeaderRaw : $decodedBody;
            } elseif (str_contains($partType, 'multipart/')) {
                $this->collectMimeParts($partHeaders, $partBody, $dsnBlocks, $embeddedHeaderTexts, $depth + 1);
            }
        }
    }

    /**
     * @return list<array{
     *   action: ?string,
     *   status: ?string,
     *   final_recipient: ?string,
     *   original_recipient: ?string,
     *   remote_mta: ?string,
     *   diagnostic_code: ?string,
     *   severity: string,
     * }>
     */
    private function parseDeliveryStatusBlock(string $block): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($block));
        $stanzas = preg_split("/\n{2,}/", $normalized) ?: [];
        $reports = [];

        foreach ($stanzas as $stanza) {
            $fields = $this->parseHeaders($stanza);
            $action = isset($fields['action']) ? strtolower(trim($fields['action'])) : null;
            $status = isset($fields['status']) ? trim($fields['status']) : null;
            $finalRecipient = $this->extractRecipientAddress($fields['final-recipient'] ?? null);
            $originalRecipient = $this->extractRecipientAddress($fields['original-recipient'] ?? null);

            if ($action === null && $status === null && $finalRecipient === null) {
                continue;
            }

            // Skip per-message header stanza (has Reporting-MTA / Arrival-Date but no recipient/action/status)
            if ($finalRecipient === null && $originalRecipient === null && $action === null) {
                continue;
            }

            $enhancedStatus = null;
            if (is_string($status) && preg_match('/\b([245]\.\d{1,3}\.\d{1,3})\b/', $status, $m)) {
                $enhancedStatus = $m[1];
            }

            $remoteMta = isset($fields['remote-mta']) ? EmailSanitizer::sanitizeHeaderValue(preg_replace('/^[^;]+;\s*/', '', $fields['remote-mta']) ?? '', 255) : null;
            $diagnostic = isset($fields['diagnostic-code']) ? EmailSanitizer::sanitizeErrorSummary($fields['diagnostic-code'], true, 500) : null;

            $severity = $this->determineSeverity($action, $enhancedStatus, $diagnostic);

            $reports[] = [
                'action' => $action,
                'status' => $enhancedStatus ?? $status,
                'final_recipient' => $finalRecipient,
                'original_recipient' => $originalRecipient,
                'remote_mta' => $remoteMta,
                'diagnostic_code' => $diagnostic,
                'severity' => $severity,
            ];
        }

        return $reports;
    }

    /**
     * @return array{
     *   action: ?string,
     *   status: ?string,
     *   final_recipient: ?string,
     *   original_recipient: ?string,
     *   remote_mta: ?string,
     *   diagnostic_code: ?string,
     *   severity: string,
     * }|null
     */
    private function parseFallbackPlainNdr(string $body): ?array
    {
        $status = null;
        if (preg_match('/\b([45]\.\d{1,3}\.\d{1,3})\b/', $body, $m)) {
            $status = $m[1];
        }

        $recipient = null;
        if (preg_match('/(?:Final-Recipient|Original-Recipient|Failed recipient|To)\s*[:<]\s*(?:rfc822;\s*)?([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $body, $m)) {
            $recipient = EmailSanitizer::normalizeEmail($m[1]);
        }

        if ($status === null && $recipient === null) {
            return null;
        }

        $severity = $this->determineSeverity(null, $status, $body);

        return [
            'action' => $severity === 'DELAYED' ? 'delayed' : 'failed',
            'status' => $status,
            'final_recipient' => $recipient,
            'original_recipient' => null,
            'remote_mta' => null,
            'diagnostic_code' => EmailSanitizer::sanitizeErrorSummary(substr($body, 0, 600), true, 500),
            'severity' => $severity,
        ];
    }

    private function determineSeverity(?string $action, ?string $status, ?string $diagnostic): string
    {
        $actionLower = strtolower((string) $action);
        $statusClass = is_string($status) && strlen($status) >= 2 && str_contains($status, '.') ? $status[0] : null;

        // Reject contradictory RFC 3464 Action + Status pairs
        if ($actionLower === 'delivered' && $statusClass !== null && $statusClass !== '2') {
            return 'CONTRADICTORY';
        }
        if ($actionLower === 'relayed' && $statusClass !== null && $statusClass !== '2') {
            return 'CONTRADICTORY';
        }
        if ($actionLower === 'expanded' && $statusClass !== null && $statusClass !== '2') {
            return 'CONTRADICTORY';
        }
        if ($actionLower === 'delayed' && $statusClass !== null && $statusClass !== '4') {
            return 'CONTRADICTORY';
        }
        if ($actionLower === 'failed' && $statusClass === '2') {
            return 'CONTRADICTORY';
        }

        if ($actionLower === 'delivered') {
            return 'DELIVERED';
        }
        if ($actionLower === 'relayed') {
            return 'RELAYED';
        }
        if ($actionLower === 'expanded') {
            return 'EXPANDED';
        }
        if ($actionLower === 'delayed') {
            return 'DELAYED';
        }
        if ($statusClass === '2') {
            return 'DELIVERED';
        }
        if ($statusClass === '5') {
            return 'PERMANENT';
        }
        if ($statusClass === '4') {
            return 'TEMPORARY';
        }

        if ($actionLower === 'failed') {
            $diagLower = strtolower((string) $diagnostic);
            if (preg_match('/\b5[0-5]\d\b/', $diagLower) || str_contains($diagLower, 'user unknown') || str_contains($diagLower, 'does not exist')) {
                return 'PERMANENT';
            }

            return 'TEMPORARY';
        }

        return 'UNKNOWN';
    }

    /**
     * @param  list<array{severity: string}>  $reports
     */
    private function classifyReports(array $reports): string
    {
        if ($reports === []) {
            return 'UNPARSEABLE';
        }

        $severities = array_column($reports, 'severity');
        if (in_array('CONTRADICTORY', $severities, true)) {
            return 'UNPARSEABLE';
        }
        if (in_array('PERMANENT', $severities, true)) {
            return 'DSN_PERMANENT';
        }
        if (in_array('TEMPORARY', $severities, true)) {
            return 'DSN_TEMPORARY';
        }
        if (in_array('DELAYED', $severities, true)) {
            return 'DSN_DELAYED';
        }
        if (in_array('RELAYED', $severities, true) || in_array('EXPANDED', $severities, true)) {
            return 'DSN_RELAYED';
        }
        if (in_array('DELIVERED', $severities, true)) {
            return 'DSN_DELIVERED';
        }

        return 'UNPARSEABLE';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitHeaderAndBody(string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        $pos = strpos($normalized, "\n\n");
        if ($pos === false) {
            return [$normalized, ''];
        }

        return [substr($normalized, 0, $pos), substr($normalized, $pos + 2)];
    }

    /**
     * Evaluate ONLY the topmost Authentication-Results header emitted by an explicitly
     * configured trusted receiving authserv-id (RFC 8601). Senders cannot satisfy this
     * check by injecting fabricated headers from untrusted authserv-ids or lower positions.
     *
     * @param  list<string>  $headerValues  Ordered top-to-bottom as received.
     * @return array{status: string, authserv_id: ?string}
     */
    private function evaluateTrustedAuthenticationResults(array $headerValues): array
    {
        $trusted = array_values(array_filter(array_map(
            static fn (mixed $h): string => strtolower(trim((string) $h)),
            (array) config('mail.monitoring.imap.trusted_authserv_ids', [])
        ), static fn (string $h): bool => $h !== ''));

        if ($trusted === [] || $headerValues === []) {
            return ['status' => self::AUTH_UNVERIFIED, 'authserv_id' => null];
        }

        // Only inspect the VERY FIRST (topmost) Authentication-Results header (added by our edge MX)
        $topmost = trim($headerValues[0]);
        if ($topmost === '') {
            return ['status' => self::AUTH_UNVERIFIED, 'authserv_id' => null];
        }

        $parts = explode(';', $topmost);
        $authservId = strtolower(trim($parts[0] ?? ''));
        if ($authservId === '' || ! in_array($authservId, $trusted, true)) {
            return ['status' => self::AUTH_UNVERIFIED, 'authserv_id' => $authservId !== '' ? $authservId : null];
        }

        $lower = strtolower($topmost);
        if (preg_match('/\b(?:dmarc=fail|spf=fail|spf=hardfail|dkim=fail)\b/', $lower) === 1) {
            return ['status' => self::AUTH_TRUSTED_FAIL, 'authserv_id' => $authservId];
        }

        if (preg_match('/\b(?:dmarc=pass|spf=pass|dkim=pass)\b/', $lower) === 1) {
            return ['status' => self::AUTH_TRUSTED_PASS, 'authserv_id' => $authservId];
        }

        return ['status' => self::AUTH_UNVERIFIED, 'authserv_id' => $authservId];
    }

    /**
     * @return array<string, list<string>>
     */
    private function parseHeaderList(string $headerText): array
    {
        $unfolded = preg_replace("/\n[ \t]+/", ' ', str_replace(["\r\n", "\r"], "\n", $headerText)) ?? $headerText;
        $headers = [];

        foreach (explode("\n", $unfolded) as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colonPos)));
            $value = trim(substr($line, $colonPos + 1));
            if ($name === '') {
                continue;
            }
            $headers[$name][] = $value;
        }

        return $headers;
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaders(string $headerText): array
    {
        $unfolded = preg_replace("/\n[ \t]+/", ' ', str_replace(["\r\n", "\r"], "\n", $headerText)) ?? $headerText;
        $headers = [];

        foreach (explode("\n", $unfolded) as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colonPos)));
            $value = trim(substr($line, $colonPos + 1));
            if ($name === '') {
                continue;
            }
            $headers[$name] = isset($headers[$name]) ? $headers[$name].' '.$value : $value;
        }

        return $headers;
    }

    private function extractBoundary(string $contentType): ?string
    {
        if (preg_match('/boundary\s*=\s*"([^"]+)"/i', $contentType, $m)) {
            return $m[1];
        }
        if (preg_match('/boundary\s*=\s*([^\s;]+)/i', $contentType, $m)) {
            return trim($m[1], "\"'");
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function splitMultipart(string $body, string $boundary): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);
        $delimiter = '--'.$boundary;
        $chunks = explode($delimiter, $normalized);
        $parts = [];

        foreach ($chunks as $idx => $chunk) {
            if ($idx === 0) {
                continue; // Preamble
            }
            $trimmed = ltrim($chunk, "\r\n");
            if (str_starts_with($chunk, '--')) {
                break; // Closing boundary
            }
            if ($trimmed !== '') {
                $parts[] = rtrim($trimmed, "\r\n");
            }
        }

        return $parts;
    }

    private function decodeTransferEncoding(string $body, string $encoding): string
    {
        return match ($encoding) {
            'quoted-printable' => quoted_printable_decode($body),
            'base64' => base64_decode(preg_replace('/\s+/', '', $body) ?? '', true) ?: $body,
            default => $body,
        };
    }

    private function extractRecipientAddress(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $value = preg_replace('/^[^;]+;\s*/', '', trim($raw)) ?? trim($raw);
        if (preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $value, $m)) {
            return EmailSanitizer::normalizeEmail($m[1]);
        }

        return null;
    }

    private function sanitizeTrackingId(string $raw): ?string
    {
        $clean = strtolower(trim($raw));
        if (preg_match('/^(nb-[a-z0-9]{10,48})$/', $clean, $m)) {
            return $m[1];
        }

        return null;
    }
}
