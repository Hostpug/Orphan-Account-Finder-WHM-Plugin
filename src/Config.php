<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * Paths and constants. The GHO_* environment variables exist only for the test
 * suite. cpsrvd maps request headers to HTTP_*, so a browser cannot set these.
 */
final class Config
{
    public const VERSION  = '1.1.0';
    public const APP_NAME = 'GenHost Orphan Finder';

    public static function dataDir(): string
    {
        return self::env('GHO_DATA_DIR', '/var/cpanel/genhost-orphan');
    }

    public static function appDir(): string
    {
        return self::env('GHO_APP_DIR', '/usr/local/genhost-orphan');
    }

    /** A system file such as /etc/userdomains; tests put a folder in front. */
    public static function sysFile(string $path): string
    {
        return self::env('GHO_SYSROOT', '') . $path;
    }

    /** @return string[] command prefix used to run whmapi1 */
    public static function whmapiCommand(): array
    {
        $cmd = json_decode(self::env('GHO_WHMAPI_CMD', ''), true);
        return is_array($cmd) && $cmd !== [] ? array_map('strval', $cmd) : ['/usr/local/cpanel/bin/whmapi1'];
    }

    public static function phpBinary(): string
    {
        return '/usr/local/cpanel/3rdparty/bin/php';
    }

    public static function nullDevice(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }

    private static function env(string $name, string $default): string
    {
        $v = getenv($name);
        return is_string($v) && $v !== '' ? $v : $default;
    }
}
