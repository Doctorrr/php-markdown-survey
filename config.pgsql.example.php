<?php

declare(strict_types=1);

// PostgreSQL example. Copy to config.local.php and change the values. Tables are created on first use.
return [
    'db' => [
        'driver' => 'pgsql',
        'dsn' => 'pgsql:host=127.0.0.1;port=5432;dbname=survey',
        'user' => 'survey',
        'pass' => 'change-me',
    ],
];
