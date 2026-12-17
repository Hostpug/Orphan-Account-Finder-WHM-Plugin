<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/** IP address and hostname helpers. */
final class Net
{
    /** One spelling per address, so "2001:DB8:0::1" and "2001:db8::1" compare equal. '' if invalid. */
    public static function ip(string $s): string
    {
        $bin = @inet_pton(trim($s));
        return $bin === false ? '' : (string)inet_ntop($bin);
    }

    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function isCidr(string $cidr): bool
    {
        $p = explode('/', $cidr);
        if (count($p) !== 2 || self::ip($p[0]) === '' || !preg_match('/^\d{1,3}$/', $p[1])) {
            return false;
        }
        return (int)$p[1] >= 1 && (int)$p[1] <= (strpos($p[0], ':') !== false ? 128 : 32);
    }

    /** @param string[] $cidrs */
    public static function inAny(string $ip, array $cidrs): bool
    {
        $a = @inet_pton($ip);
        if ($a === false) {
            return false;
        }
        foreach ($cidrs as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $n    = @inet_pton($net);
            $bits = (int)$bits;
            if ($n === false || strlen($n) !== strlen($a)) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $rest  = $bits % 8;
            if (strncmp($a, $n, $bytes) !== 0) {
                continue;
            }
            $mask = (0xff << (8 - $rest)) & 0xff;
            if ($rest === 0 || (ord($a[$bytes]) & $mask) === (ord($n[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    /** A DNS name we are willing to look up; "*.example.com" is allowed. */
    public static function isHost(string $s): bool
    {
        return strlen($s) <= 253
            && preg_match('/^(\*\.)?([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $s) === 1;
    }
}
