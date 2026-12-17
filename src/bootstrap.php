<?php
declare(strict_types=1);

namespace GenHost\Orphan;

ini_set('display_errors', '0');
error_reporting(E_ALL);

if (PHP_VERSION_ID < 70400) {
    echo "Content-Type: text/plain\r\n\r\nGenHost Orphan Finder needs PHP 7.4 or newer.";
    exit(1);
}

foreach (['Config', 'Errors', 'Request', 'Response', 'Csrf', 'Net', 'DnsClient', 'WhmApi', 'Store', 'Server', 'Classifier', 'Scanner', 'View', 'App'] as $file) {
    require_once __DIR__ . '/' . $file . '.php';
}
