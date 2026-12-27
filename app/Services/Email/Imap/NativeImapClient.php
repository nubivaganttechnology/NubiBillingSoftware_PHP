<?php

namespace App\Services\Email\Imap;

use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\EmailSanitizer;
use RuntimeException;

/**
 * Native PHP ext-imap adapter (used automatically when ext-imap is loaded, e.g., MilesWeb PHP 8.5.14).
 *
 * Security notes:
 * - Enforces TLS certificate validation when mail.monitoring.imap.verify_peer is true.
 * - Uses FT_PEEK to avoid altering mailbox \Seen flags during bounce polling.
 * - Clears imap_errors() / imap_alerts() without leaking credentials into logs or exceptions.
 */
class NativeImapClient implements ImapClientInterface
{
    /** @var mixed|null IMAP\Connection resource */
    private mixed $stream = null;

    private string $baseMailboxSpec = '';

    private string $host = '';

    private int $port = 993;

    private string $encryption = 'ssl';

    private string $username = '';

    private string $password = '';

    public function connect(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
    ): void {
        if (! extension_loaded('imap') || ! function_exists('imap_open')) {
            throw new RuntimeException('Native PHP ext-imap extension is not available.');
        }

        $cleanHost = trim($host);
        if ($cleanHost === '' || preg_match('/[\r\n\0\/{}]/', $cleanHost)) {
            throw new RuntimeException('Invalid IMAP host configuration.');
        }

        $this->close();

        $this->host = $cleanHost;
        $this->port = $port;
        $this->encryption = strtolower(trim($encryption));
        $this->username = $username;
        $this->password = $password;

        $connectTimeout = max(3, (int) config('mail.monitoring.imap.connect_timeout_seconds', 10));
        $readTimeout = max(5, (int) config('mail.monitoring.imap.read_timeout_seconds', 15));
        $verifyPeer = (bool) config('mail.monitoring.imap.verify_peer', true);

        imap_timeout(IMAP_OPENTIMEOUT, $connectTimeout);
        imap_timeout(IMAP_READTIMEOUT, $readTimeout);
        imap_timeout(IMAP_WRITETIMEOUT, $readTimeout);
        imap_timeout(IMAP_CLOSETIMEOUT, 5);

        $tlsFlags = match ($this->encryption) {
            'ssl' => '/imap/ssl',
            'tls', 'starttls' => '/imap/tls',
            default => '/imap/ssl',
        };
        $certFlag = $verifyPeer ? '/validate-cert' : '/novalidate-cert';
        $this->baseMailboxSpec = "{{$this->host}:{$this->port}{$tlsFlags}{$certFlag}}";

        $stream = @imap_open($this->baseMailboxSpec.'INBOX', $this->username, $this->password, OP_HALFOPEN, 1);
        $this->clearImapErrors();

        if ($stream === false) {
            $this->password = '';
            throw new RuntimeException('Native IMAP connection or authentication failed.');
        }

        $this->stream = $stream;
    }

    public function select(string $folder): array
    {
        $this->assertConnected();
        $cleanFolder = $this->sanitizeFolder($folder);
        $spec = $this->baseMailboxSpec.$cleanFolder;

        $reopened = @imap_reopen($this->stream, $spec);
        if (! $reopened) {
            $this->clearImapErrors();
            throw new RuntimeException("Native IMAP SELECT failed for folder [{$cleanFolder}].");
        }

        $status = @imap_status($this->stream, $spec, SA_UIDVALIDITY | SA_UIDNEXT | SA_MESSAGES);
        $this->clearImapErrors();

        if (! is_object($status) || (int) ($status->uidvalidity ?? 0) <= 0) {
            throw new RuntimeException("Native IMAP failed to retrieve UIDVALIDITY for folder [{$cleanFolder}].");
        }

        return [
            'uid_validity' => (int) $status->uidvalidity,
            'uid_next' => isset($status->uidnext) ? (int) $status->uidnext : null,
            'exists' => isset($status->messages) ? (int) $status->messages : 0,
        ];
    }

    public function searchSinceUid(int $minUid): array
    {
        $this->assertConnected();
        $floor = max(1, $minUid);

        $results = @imap_search($this->stream, "UID {$floor}:*", SE_UID);
        $lastErr = function_exists('imap_last_error') ? @imap_last_error() : false;
        $this->clearImapErrors();

        if ($results === false && is_string($lastErr) && $lastErr !== '') {
            throw new ImapOperationException('Native IMAP UID SEARCH failed.', ImapOperationException::STAGE_SEARCH, false, true);
        }

        if (! is_array($results)) {
            return [];
        }

        $uids = [];
        foreach ($results as $uid) {
            $intUid = (int) $uid;
            if ($intUid >= $floor) {
                $uids[] = $intUid;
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

        $overview = @imap_fetch_overview($this->stream, (string) $uid, FT_UID);
        $lastErr = function_exists('imap_last_error') ? @imap_last_error() : false;
        $this->clearImapErrors();

        if ($overview === false && is_string($lastErr) && $lastErr !== '') {
            throw new ImapOperationException('Native IMAP size overview failed.', ImapOperationException::STAGE_FETCH, false, true);
        }

        if (is_array($overview) && isset($overview[0]->size) && (int) $overview[0]->size > $maxBytes) {
            return null;
        }

        $header = @imap_fetchheader($this->stream, $uid, FT_UID | FT_PREFETCHTEXT);
        $body = @imap_body($this->stream, $uid, FT_UID | FT_PEEK);
        $this->clearImapErrors();

        if (! is_string($header) || ! is_string($body)) {
            throw new ImapOperationException('Native IMAP FETCH failed for message.', ImapOperationException::STAGE_FETCH, false, true);
        }

        $raw = $header.$body;
        if (strlen($raw) > $maxBytes) {
            return null;
        }

        return $raw;
    }

    public function appendRawMessage(string $folder, string $rawMime, array $flags = ['\\Seen']): array
    {
        $this->assertConnected();
        $cleanFolder = $this->sanitizeFolder($folder);
        $normalized = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $rawMime));
        $options = $flags !== [] ? implode(' ', array_filter(array_map('trim', $flags))) : null;

        $appended = @imap_append($this->stream, $this->baseMailboxSpec.$cleanFolder, $normalized, $options);
        $this->clearImapErrors();

        if (! $appended) {
            // Native imap_append does not expose whether bytes were transmitted before failure; treat conservatively as AMBIGUOUS
            throw new ImapOperationException("Native IMAP APPEND failed or timed out for folder [{$cleanFolder}].", ImapOperationException::STAGE_APPEND_IN_FLIGHT, true, false);
        }

        $status = @imap_status($this->stream, $this->baseMailboxSpec.$cleanFolder, SA_UIDVALIDITY | SA_UIDNEXT);
        $this->clearImapErrors();

        return [
            'appended' => true,
            'uid_validity' => is_object($status) && isset($status->uidvalidity) ? (int) $status->uidvalidity : null,
            'uid' => is_object($status) && isset($status->uidnext) ? max(1, (int) $status->uidnext - 1) : null,
        ];
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            @imap_close($this->stream);
            $this->clearImapErrors();
        }
        $this->stream = null;
        $this->password = '';
    }

    public function __destruct()
    {
        $this->close();
    }

    private function assertConnected(): void
    {
        if ($this->stream === null) {
            throw new RuntimeException('Native IMAP stream is not connected.');
        }
    }

    private function sanitizeFolder(string $folder): string
    {
        $clean = trim($folder);
        if ($clean === '' || preg_match('/[\r\n\0{}]/', $clean)) {
            throw new RuntimeException('Invalid IMAP folder name.');
        }

        return EmailSanitizer::sanitizeHeaderValue($clean, 100);
    }

    private function clearImapErrors(): void
    {
        if (function_exists('imap_errors')) {
            @imap_errors();
        }
        if (function_exists('imap_alerts')) {
            @imap_alerts();
        }
    }
}
