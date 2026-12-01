<?php
declare(strict_types=1);

if (!defined('PWG_PRIVACY_AUTOLOAD_REGISTERED')) {
    define('PWG_PRIVACY_AUTOLOAD_REGISTERED', true);

    spl_autoload_register(static function (string $class): void {
        $prefix = 'PiwigoPrivacy\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        if ($relative === '' || str_contains($relative, '..') || str_contains($relative, "\0")) {
            return;
        }
        $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}
