<?php

declare(strict_types=1);

$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($vendorAutoload)) {
    fwrite(STDERR, "Missing vendor/autoload.php. Please run `composer install` in the repository root first.\n");
    exit(1);
}

require_once $vendorAutoload;
