<?php

/*
|--------------------------------------------------------------------------
| Backups (round 4 review, P1)
|--------------------------------------------------------------------------
|
| `php artisan edutrust:backup` writes one zip with the database and the
| uploaded files. The second folder and the hour are chosen on the Backups
| screen, not here.
*/

return [
    // Where the backups of this computer are kept. Never inside a folder the
    // web server hands out.
    'folder' => env('BACKUP_FOLDER') ?: storage_path('app/backups'),

    // The folder that holds mysqldump and mysql, when they are not beside PHP
    // (as in XAMPP) or on the PATH.
    'mysql_bin' => env('MYSQL_BIN'),

    // Every backup of the last days, then the last one of each month. Each
    // holds all the uploaded files, so this is some thirteen copies of them.
    'keep_days' => 7,
    'keep_months' => 6,

    // What a backup leaves free on the disk of the database, which stops
    // working when its disk is full.
    'keep_free_mb' => 2048,

    // Minutes allowed for one dump or one load.
    'timeout_minutes' => 60,

    /*
    | The cloud (2027-01-02): one area per school in the Cloudflare R2 account
    | of EduTrust. The database goes up after each backup; every uploaded file
    | goes up once, soon after it is saved. The key, secret and bucket are in
    | .env only. Nothing is sent while they are empty.
    */
    'cloud' => [
        'bucket' => env('CLOUD_BACKUP_BUCKET'),
        // Database backups kept in the cloud: all of the last days, then the
        // last one of each month. The area itself refuses to remove anything
        // younger than its lock (30 days).
        'keep_days' => 35,
        'keep_months' => 12,
        // Backups waiting on this computer for the internet, newest kept.
        'waiting' => 6,
        // Seconds one run may spend sending files.
        'seconds' => 600,
    ],
];
