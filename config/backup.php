<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Local Encrypted Backup Configuration (Phase 4)
    |--------------------------------------------------------------------------
    |
    | Set BACKUP_ENCRYPTION_KEY in local .env to a 256-bit key formatted as:
    |   base64:<44-char-base64>   OR   <64-hex-chars>
    |
    | Keep encryption keys strictly isolated from source control, git history,
    | log streams, and central application logs.
    */
    'encryption_key' => env('BACKUP_ENCRYPTION_KEY'),

    'storage_path' => storage_path('app/encrypted_backups'),

    'mysqldump_binary' => env('MYSQLDUMP_BINARY', 'mysqldump'),
    'mysql_binary' => env('MYSQL_BINARY', 'mysql'),
];
