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
// Development server (php -S): let it serve the app's own static files.
if (PHP_SAPI === 'cli-server' && preg_match('~^/assets/[a-z0-9.-]+$~', (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}
require __DIR__ . '/vendor/autoload.php';

AnyMailMcp\App::run(__DIR__);
