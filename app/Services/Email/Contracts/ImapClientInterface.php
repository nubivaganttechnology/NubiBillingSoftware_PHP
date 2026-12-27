<?php

namespace App\Services\Email\Contracts;

interface ImapClientInterface
{
    /**
     * Open TLS connection and authenticate to the IMAP mailbox.
     */
    public function connect(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
    ): void;

    /**
     * Select a mailbox folder and return UID metadata.
     *
     * @return array{uid_validity: int, uid_next: ?int, exists: int}
     */
    public function select(string $folder): array;

    /**
     * Return message UIDs strictly greater than or equal to $minUid in ascending order.
     *
     * @return list<int>
     */
    public function searchSinceUid(int $minUid): array;

    /**
     * Fetch the raw RFC 5322 message bytes using BODY.PEEK[] (does not modify \Seen flag).
     * Returns null if message does not exist or exceeds $maxBytes.
     */
    public function fetchRawMessage(int $uid, int $maxBytes): ?string;

    /**
     * Append a raw RFC 5322 message to the target folder (e.g., "Sent").
     *
     * @param  list<string>  $flags
     * @return array{appended: bool, uid_validity: ?int, uid: ?int}
     */
    public function appendRawMessage(string $folder, string $rawMime, array $flags = ['\\Seen']): array;

    /**
     * Gracefully close the IMAP session.
     */
    public function close(): void;
}
