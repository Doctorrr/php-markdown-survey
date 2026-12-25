<?php

declare(strict_types=1);

// MySQL 8 / MariaDB 10.6+ example. Copy to config.local.php and change the values. Tables are created on first use.
return [
    'db' => [
        'driver' => 'mysql',
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=survey;charset=utf8mb4',
        'user' => 'survey',
        'pass' => 'change-me',
    ],
];
