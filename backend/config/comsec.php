<?php

/*
 * ComSec's SQL Server database, read with a read-only login (D-032, COMSEC_DATABASE.md), and
 * the backend's copy of it. The login details are in the AI PC's .env only.
 */
return [
    'db' => [
        'server' => env('COMSEC_DB_SERVER'),
        'database' => env('COMSEC_DB_DATABASE', 'Secretary'),
        'username' => env('COMSEC_DB_USERNAME'),
        'password' => env('COMSEC_DB_PASSWORD'),
    ],
    // The copy: a folder beside the backend's own database, in the data folder (never Dropbox).
    'mirror_dir' => env('COMSEC_MIRROR_DIR'),
    // Older copies kept (the newest is always in use).
    'mirror_keep' => 2,
    // A whole export may take this long before it is given up.
    'export_timeout' => 1800,
];
