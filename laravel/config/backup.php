<?php

return [
    'directory' => storage_path('app/private/platform-backups'),
    'key' => env('BACKUP_ENCRYPTION_KEY'),
    'dump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    'mysql' => env('BACKUP_MYSQL_CLIENT', 'mysql'),
    'restore_database' => env('BACKUP_RESTORE_DATABASE'),
    'restore_username' => env('BACKUP_RESTORE_USERNAME'),
    'restore_password' => env('BACKUP_RESTORE_PASSWORD'),
];
