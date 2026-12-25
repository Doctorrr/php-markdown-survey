<?php

declare(strict_types=1);

// Minimal PSR-4 autoloader: production needs no Composer and no vendor/ directory.
spl_autoload_register(static function (string $class): void {
    $prefix = 'MarkSurvey\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
