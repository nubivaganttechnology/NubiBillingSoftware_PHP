<?php

namespace App\Services\Email\Imap;

use RuntimeException;
use Throwable;

/**
 * Structured IMAP operation exception eliminating brittle exception-message string matching.
 */
class ImapOperationException extends RuntimeException
{
    public const STAGE_CONNECT = 'CONNECT';

    public const STAGE_AUTH = 'AUTH';

    public const STAGE_SELECT = 'SELECT';

    public const STAGE_SEARCH = 'SEARCH';

    public const STAGE_FETCH = 'FETCH';

    public const STAGE_APPEND_PRE_TRANSFER = 'APPEND_PRE_TRANSFER';

    public const STAGE_APPEND_IN_FLIGHT = 'APPEND_IN_FLIGHT';

    public function __construct(
        string $message,
        public readonly string $stage,
        public readonly bool $isAmbiguous = false,
        public readonly bool $isTemporary = true,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
