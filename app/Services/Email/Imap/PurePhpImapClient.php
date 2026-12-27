<?php

namespace App\Services\Email\Imap;

use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\EmailSanitizer;
use RuntimeException;

/**
 * Minimal zero-dependency RFC 3501 TLS IMAP client using PHP streams + ext-openssl.
 * Compatible with PHP 8.4/8.5 without requiring PECL ext-imap.
 */
class PurePhpImapClient implements ImapClientInterface
{
    private const MAX_LINE_BYTES = 65536;

    private const MAX_UNTAGGED_LINES = 5000;

    /** @var resource|null */
    private $socket = null;

    private int $tagCounter = 0;

    public function connect(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
    ): void {
        if ($this->socket !== null) {
            $this->close();
        }

        $cleanHost = trim($host);
        if ($cleanHost === '' || preg_match('/[\r\n\0]/', $cleanHost)) {
            throw new RuntimeException('Invalid IMAP host configuration.');
        }

        $connectTimeout = max(3, (int) config('mail.monitoring.imap.connect_timeout_seconds', 10));
        $readTimeout = max(5, (int) config('mail.monitoring.imap.read_timeout_seconds', 15));
        $verifyPeer = (bool) config('mail.monitoring.imap.verify_peer', true);
        $verifyPeerName = (bool) config('mail.monitoring.imap.verify_peer_name', true);
        $caFile = config('mail.monitoring.imap.ca_file');

        $sslOptions = [
            'verify_peer' => $verifyPeer,
            'verify_peer_name' => $verifyPeerName,
            'peer_name' => $cleanHost,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'allow_self_signed' => ! $verifyPeer,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        if (is_string($caFile) && $caFile !== '' && is_file($caFile)) {
            $sslOptions['cafile'] = $caFile;
        }

        $enc = strtolower(trim($encryption));
        $transport = $enc === 'ssl' ? 'ssl' : 'tcp';
        $context = stream_context_create(['ssl' => $sslOptions]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            "{$transport}://{$cleanHost}:{$port}",
            $errno,
            $errstr,
            $connectTimeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (! is_resource($socket)) {
            throw new RuntimeException(sprintf('IMAP connection failed (%d): %s', $errno, EmailSanitizer::sanitizeErrorSummary($errstr, true) ?? 'Unable to connect'));
        }

        stream_set_timeout($socket, $readTimeout);
        $this->socket = $socket;
        $this->tagCounter = 0;

        // Read greeting line
        $greeting = $this->readLine();
        if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
            $this->close();
            throw new RuntimeException('Unexpected IMAP greeting: '.(EmailSanitizer::sanitizeErrorSummary($greeting, true) ?? 'invalid'));
        }

        // Upgrade to TLS when using STARTTLS mode
        if ($enc === 'tls' || $enc === 'starttls') {
            $resp = $this->sendCommand('STARTTLS');
            if (! $resp['ok']) {
                $this->close();
                throw new RuntimeException('IMAP STARTTLS failed.');
            }
            $crypto = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($crypto !== true) {
                $this->close();
                throw new RuntimeException('IMAP TLS handshake failed.');
            }
        }

        // Check server capabilities for LOGINDISABLED before sending credentials
        $capResp = $this->sendCommand('CAPABILITY');
        if ($capResp['ok']) {
            $caps = strtoupper(implode(' ', $capResp['lines']));
            if (preg_match('/\bLOGINDISABLED\b/', $caps) && $enc !== 'tls' && $enc !== 'starttls') {
                $this->close();
                throw new RuntimeException('IMAP server advertises LOGINDISABLED over current transport.');
            }
        }

        // Authenticate via LOGIN command (values escaped, never echoed in exception messages)
        $loginResp = $this->sendCommand('LOGIN '.$this->quote($username).' '.$this->quote($password));
        $password = '';
        if (! $loginResp['ok']) {
            $this->close();
            throw new RuntimeException('IMAP authentication failed.');
        }
    }

    public function select(string $folder): array
    {
        $this->assertConnected();
        $resp = $this->sendCommand('SELECT '.$this->quote($folder));
        if (! $resp['ok']) {
            throw new RuntimeException("IMAP SELECT failed for folder [{$folder}].");
        }

        $uidValidity = 0;
        $uidNext = null;
        $exists = 0;

        foreach ($resp['lines'] as $line) {
            if (preg_match('/\[UIDVALIDITY\s+(\d+)\]/i', $line, $m)) {
                $uidValidity = (int) $m[1];
            }
            if (preg_match('/\[UIDNEXT\s+(\d+)\]/i', $line, $m)) {
                $uidNext = (int) $m[1];
            }
            if (preg_match('/^\*\s+(\d+)\s+EXISTS\b/i', $line, $m)) {
                $exists = (int) $m[1];
            }
        }

        if ($uidValidity <= 0) {
            throw new RuntimeException("IMAP server did not return a valid UIDVALIDITY for folder [{$folder}].");
        }

        return [
            'uid_validity' => $uidValidity,
            'uid_next' => $uidNext,
            'exists' => $exists,
        ];
    }

    public function searchSinceUid(int $minUid): array
    {
        $this->assertConnected();
        $floor = max(1, $minUid);
        $resp = $this->sendCommand("UID SEARCH UID {$floor}:*");
        if (! $resp['ok']) {
            throw new ImapOperationException('IMAP UID SEARCH failed.', ImapOperationException::STAGE_SEARCH, false, true);
        }

        $uids = [];
        foreach ($resp['lines'] as $line) {
            if (preg_match('/^\*\s+SEARCH(?:\s+(.*))?$/i', $line, $m)) {
                $parts = preg_split('/\s+/', trim((string) ($m[1] ?? ''))) ?: [];
                foreach ($parts as $part) {
                    if ($part !== '' && ctype_digit($part)) {
                        $uid = (int) $part;
                        if ($uid >= $floor) {
                            $uids[] = $uid;
                        }
                    }
                }
            }
        }

        $uids = array_values(array_unique($uids));
        sort($uids, SORT_NUMERIC);

        return $uids;
    }

    public function fetchRawMessage(int $uid, int $maxBytes): ?string
    {
        $this->assertConnected();
        if ($uid <= 0) {
            return null;
        }

        // Check RFC822.SIZE first to avoid downloading oversized messages into memory
        try {
            $sizeResp = $this->sendCommand("UID FETCH {$uid} (RFC822.SIZE)");
        } catch (RuntimeException $e) {
            throw new ImapOperationException($e->getMessage(), ImapOperationException::STAGE_FETCH, false, true, $e);
        }

        if (! $sizeResp['ok']) {
            throw new ImapOperationException('IMAP RFC822.SIZE fetch failed.', ImapOperationException::STAGE_FETCH, false, true);
        }

        foreach ($sizeResp['lines'] as $line) {
            if (preg_match('/RFC822\.SIZE\s+(\d+)/i', $line, $m)) {
                if ((int) $m[1] > $maxBytes) {
                    return null;
                }
            }
        }

        $tag = $this->nextTag();
        $this->writeRaw("{$tag} UID FETCH {$uid} (BODY.PEEK[])\r\n");

        $rawMessage = null;
        $lineCount = 0;
        while (true) {
            if (++$lineCount > self::MAX_UNTAGGED_LINES) {
                throw new ImapOperationException('IMAP FETCH exceeded maximum response line limit.', ImapOperationException::STAGE_FETCH, false, true);
            }

            try {
                $line = $this->readLine();
            } catch (RuntimeException $e) {
                throw new ImapOperationException($e->getMessage(), ImapOperationException::STAGE_FETCH, false, true, $e);
            }

            if ($this->isTaggedCompletion($line, $tag)) {
                if (! $this->isOkCompletion($line, $tag)) {
                    throw new ImapOperationException('IMAP FETCH returned non-OK completion.', ImapOperationException::STAGE_FETCH, false, true);
                }
                break;
            }

            if (preg_match('/\{(\d+)\}\r?$/', $line, $m)) {
                $length = (int) $m[1];
                if ($length < 0 || $length > $maxBytes) {
                    $this->discardBytes(max(0, min($length, $maxBytes * 2)));
                    $rawMessage = null;

                    continue;
                }

                try {
                    $body = $this->readExact($length);
                } catch (RuntimeException $e) {
                    throw new ImapOperationException($e->getMessage(), ImapOperationException::STAGE_FETCH, false, true, $e);
                }

                if (stripos($line, 'BODY[]') !== false || $rawMessage === null) {
                    $rawMessage = $body;
                }
            }
        }

        return $rawMessage;
    }

    public function appendRawMessage(string $folder, string $rawMime, array $flags = ['\\Seen']): array
    {
        $this->assertConnected();
        $normalized = $this->normalizeCrlf($rawMime);
        $byteLength = strlen($normalized);

        $flagClause = '';
        if ($flags !== []) {
            $safeFlags = array_filter(array_map(static fn (string $f): string => trim($f), $flags), static fn (string $f): bool => $f !== '' && ! preg_match('/[\r\n()]/', $f));
            if ($safeFlags !== []) {
                $flagClause = ' ('.implode(' ', $safeFlags).')';
            }
        }

        $tag = $this->nextTag();
        try {
            $this->writeRaw("{$tag} APPEND ".$this->quote($folder)."{$flagClause} {{$byteLength}}\r\n");
            $cont = $this->readLine();
        } catch (RuntimeException $e) {
            throw new ImapOperationException('IMAP APPEND failed before literal transfer.', ImapOperationException::STAGE_APPEND_PRE_TRANSFER, false, true, $e);
        }

        if (! str_starts_with($cont, '+')) {
            throw new ImapOperationException('IMAP APPEND rejected before literal transfer: '.(EmailSanitizer::sanitizeErrorSummary($cont, true) ?? 'no continuation'), ImapOperationException::STAGE_APPEND_PRE_TRANSFER, false, true);
        }

        // Literal bytes are now in flight: any transport failure from here onward is strictly AMBIGUOUS
        try {
            $this->writeRaw($normalized."\r\n");

            while (true) {
                $line = $this->readLine();
                if ($this->isTaggedCompletion($line, $tag)) {
                    if (! $this->isOkCompletion($line, $tag)) {
                        throw new ImapOperationException('IMAP APPEND rejected by server.', ImapOperationException::STAGE_APPEND_PRE_TRANSFER, false, true);
                    }

                    $uidValidity = null;
                    $uid = null;
                    if (preg_match('/\[APPENDUID\s+(\d+)\s+(\d+)\]/i', $line, $m)) {
                        $uidValidity = (int) $m[1];
                        $uid = (int) $m[2];
                    }

                    return [
                        'appended' => true,
                        'uid_validity' => $uidValidity,
                        'uid' => $uid,
                    ];
                }
            }
        } catch (ImapOperationException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new ImapOperationException('IMAP APPEND outcome ambiguous after literal transfer began.', ImapOperationException::STAGE_APPEND_IN_FLIGHT, true, false, $e);
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            try {
                $tag = $this->nextTag();
                @fwrite($this->socket, "{$tag} LOGOUT\r\n");
            } catch (\Throwable) {
            }
            @fclose($this->socket);
        }

        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return array{ok: bool, completion: string, lines: list<string>}
     */
    private function sendCommand(string $command): array
    {
        $tag = $this->nextTag();
        $this->writeRaw("{$tag} {$command}\r\n");

        $lines = [];
        $lineCount = 0;
        while (true) {
            if (++$lineCount > self::MAX_UNTAGGED_LINES) {
                throw new RuntimeException('IMAP command exceeded maximum response line limit.');
            }

            $line = $this->readLine();
            if ($this->isTaggedCompletion($line, $tag)) {
                return [
                    'ok' => $this->isOkCompletion($line, $tag),
                    'completion' => $line,
                    'lines' => $lines,
                ];
            }

            if (preg_match('/\{(\d+)\}\r?$/', $line, $m)) {
                $literalLen = (int) $m[1];
                $literal = $literalLen <= 262144 ? $this->readExact($literalLen) : $this->discardAndPlaceholder($literalLen);
                $lines[] = $line."\n".$literal;
            } else {
                $lines[] = $line;
            }
        }
    }

    private function quote(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value)) {
            throw new RuntimeException('IMAP parameter contains forbidden control characters.');
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    private function nextTag(): string
    {
        $this->tagCounter++;

        return sprintf('A%04d', $this->tagCounter);
    }

    private function assertConnected(): void
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket is not connected.');
        }
    }

    private function writeRaw(string $data): void
    {
        $total = strlen($data);
        $written = 0;

        while ($written < $total) {
            $bytes = @fwrite($this->socket, substr($data, $written));
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('IMAP socket write failed.');
            }
            $written += $bytes;
        }
    }

    private function readLine(): string
    {
        $line = @fgets($this->socket, self::MAX_LINE_BYTES);
        if ($line === false) {
            $meta = is_resource($this->socket) ? stream_get_meta_data($this->socket) : [];
            if (! empty($meta['timed_out'])) {
                throw new RuntimeException('IMAP socket read timed out.');
            }
            throw new RuntimeException('IMAP connection closed unexpectedly.');
        }

        if (strlen($line) >= self::MAX_LINE_BYTES - 1 && ! str_ends_with($line, "\n")) {
            throw new RuntimeException('IMAP server response line exceeded safety limit.');
        }

        return rtrim($line, "\r\n");
    }

    private function readExact(int $length): string
    {
        $buffer = '';
        $remaining = $length;

        while ($remaining > 0) {
            $chunk = @fread($this->socket, $remaining);
            if ($chunk === false || $chunk === '') {
                $meta = is_resource($this->socket) ? stream_get_meta_data($this->socket) : [];
                if (! empty($meta['timed_out'])) {
                    throw new RuntimeException('IMAP literal read timed out.');
                }
                throw new RuntimeException('IMAP connection closed during literal transfer.');
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $buffer;
    }

    private function discardBytes(int $length): void
    {
        $remaining = $length;
        while ($remaining > 0) {
            $chunk = @fread($this->socket, min(8192, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $remaining -= strlen($chunk);
        }
    }

    private function discardAndPlaceholder(int $length): string
    {
        $this->discardBytes($length);

        return '[TRUNCATED]';
    }

    private function isTaggedCompletion(string $line, string $tag): bool
    {
        return str_starts_with($line, "{$tag} ");
    }

    private function isOkCompletion(string $line, string $tag): bool
    {
        return stripos($line, "{$tag} OK") === 0;
    }

    private function normalizeCrlf(string $raw): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);

        return str_replace("\n", "\r\n", $normalized);
    }
}
