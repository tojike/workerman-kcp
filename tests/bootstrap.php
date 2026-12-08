<?php

declare(strict_types=1);

$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} else {
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Workerman\\')) {
            $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
}
