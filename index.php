<?php
declare(strict_types=1);

// any-mail-mcp-php front controller. Upload this folder to any PHP 8.2+ web host and open it in the browser.

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('any-mail-mcp-php needs PHP 8.2 or newer (this server runs ' . PHP_VERSION . ').');
}
if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    http_response_code(500);
    exit('Dependencies missing: upload the release package (which includes vendor/) or run "composer install".');
}
require __DIR__ . '/vendor/autoload.php';

AnyMailMcp\App::run(__DIR__);
