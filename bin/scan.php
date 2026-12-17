<?php
// GenHost Orphan Finder: one scan. Run by cron every night and by "Scan now".
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || (function_exists('posix_geteuid') && posix_geteuid() !== 0 && getenv('GHO_DATA_DIR') === false)) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require __DIR__ . '/../src/bootstrap.php';

use GenHost\Orphan\Config;
use GenHost\Orphan\DnsClient;
use GenHost\Orphan\Scanner;
use GenHost\Orphan\Server;
use GenHost\Orphan\Store;
use GenHost\Orphan\WhmApi;

ini_set('memory_limit', '512M');
$store = new Store(Config::dataDir());
ini_set('log_errors', '1');
ini_set('error_log', $store->dir() . '/error.log');
try {
    $scanner = new Scanner($store, new Server(new WhmApi()), new DnsClient($store->state()['settings']['resolvers']));
    echo $scanner->run() ? "Scan finished.\n" : "A scan is already running.\n";
} catch (\Throwable $e) {
    error_log(get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    fwrite(STDERR, 'Scan failed: ' . $e->getMessage() . "\n");
    exit(1);
}
