<?php
declare(strict_types=1);

/**
 * Autoloader for the framework-agnostic SEP gateway library.
 *
 * Prefer Composer when vendor/ is present (loads PSR-7/17/18 + WPDev\SepGateway\).
 * Falls back to a lightweight PSR-4 map for zero-install CurlClient usage.
 *
 * Namespace: WPDev\SepGateway\
 */

$composer = __DIR__ . '/vendor/autoload.php';
if (is_readable($composer)) {
    require_once $composer;

    return;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'WPDev\\SepGateway\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = (string) substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_readable($path)) {
        require_once $path;
    }
});
