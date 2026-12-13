<?php

declare(strict_types=1);

/**
 * Lightweight bootstrap for the CLI scripts.
 *
 * Composer is optional. If vendor/autoload.php exists it is used; otherwise a
 * minimal PSR-4 autoloader keeps the project runnable from a plain checkout.
 */

$composerAutoload = __DIR__ . '/vendor/autoload.php';

if (is_file($composerAutoload)) {
    require $composerAutoload;
    return;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Logophilia\\Downloads\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($path)) {
        require $path;
    }
});
