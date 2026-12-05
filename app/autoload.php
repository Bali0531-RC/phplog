<?php

declare(strict_types=1);

/**
 * Dependency-free PSR-4-ish autoloader for the App\ namespace.
 * Keeping this here means the project runs on plain shared hosting
 * without Composer.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
