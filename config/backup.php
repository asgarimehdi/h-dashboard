<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Off-host backup copy (issue #2270)
    |--------------------------------------------------------------------------
    |
    | The backup command writes its archive locally. When `disk` names a
    | configured filesystem disk (for example `s3`, or a custom `local` disk
    | mounted from another host), every completed archive is also copied to
    | `path` on that disk automatically.
    |
    | Leave `disk` empty to keep backups local-only. Credentials and endpoints
    | belong in the disk's own environment variables (for example
    | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_BUCKET` in
    | `config/filesystems.php`) — never in source code.
    |
    */

    'offhost' => [
        'disk' => env('BACKUP_OFFHOST_DISK'),
        'path' => env('BACKUP_OFFHOST_PATH', 'backups'),
    ],

];
