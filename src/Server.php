<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/** What this server knows about itself: accounts, domains, addresses, traffic. */
final class Server
{
    private WhmApi $api;

    public function __construct(WhmApi $api)
    {
        $this->api = $api;
    }

    /** @return array<string,array<string,mixed>> */
    public function accounts(): array
    {
        $out = [];
        foreach ((array)($this->api->call('listaccts')['acct'] ?? []) as $a) {
            if (!is_array($a) || !isset($a['user'], $a['domain'])) {
                continue;
            }
            $ips = array_merge([(string)($a['ip'] ?? '')], array_filter((array)($a['ipv6'] ?? []), 'is_string'));
            $out[(string)$a['user']] = [
                'domain'    => strtolower((string)$a['domain']),
                'owner'     => (string)($a['owner'] ?? ''),
                'email'     => (string)($a['email'] ?? ''),
                'plan'      => (string)($a['plan'] ?? ''),
                'suspended' => !empty($a['suspended']),
                'disk_mb'   => self::mb((string)($a['diskused'] ?? '')),
                'created'   => (int)($a['unix_startdate'] ?? 0),
                'ips'       => array_values(array_filter(array_map([Net::class, 'ip'], $ips))),
            ];
        }
        if ($out === []) {
            throw new ScanException('WHM returned no cPanel accounts.');
        }
        return $out;
    }

    /**
     * Every domain of every account (main, addon, alias, subdomain).
     * @return array<string,string[]> user => domains
     */
    public function domains(): array
    {
        $file  = Config::sysFile('/etc/userdomains');
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false || $lines === []) {
            // Without it, addon domains would be missed and live accounts called orphans.
            throw new ScanException("Could not read $file.");
        }
        $out = [];
        foreach ($lines as $line) {
            $p = explode(':', $line, 2);
            if (count($p) === 2 && trim($p[0]) !== '*') {
                $out[trim($p[1])][] = strtolower(trim($p[0]));
            }
        }
        return $out;
    }

    /**
     * Public addresses of this server. listips also gives the public side of NAT.
     * @param array<string,array<string,mixed>> $accounts
     * @param string[] $extra
     * @return array<string,true>
     */
    public function addresses(array $accounts, array $extra): array
    {
        $found = $extra;
        foreach ((array)($this->api->call('listips')['ip'] ?? []) as $row) {
            if (is_array($row)) {
                $found[] = (string)($row['ip'] ?? '');
                $found[] = (string)($row['public_ip'] ?? '');
            }
        }
        foreach ($accounts as $a) {
            array_push($found, ...$a['ips']);
        }
        foreach ((array)@file(Config::sysFile('/proc/net/if_inet6'), FILE_IGNORE_NEW_LINES) as $line) {
            if (is_string($line) && preg_match('/^([0-9a-f]{32})\s/', $line, $m)) {
                $found[] = implode(':', str_split($m[1], 4));
            }
        }
        $out = [];
        foreach ($found as $ip) {
            $ip = Net::ip($ip);
            if ($ip !== '' && Net::isPublic($ip)) {
                $out[$ip] = true;
            }
        }
        if ($out === []) {
            throw new ScanException('No public IP address was found for this server. Add it under Settings, Extra server IPs.');
        }
        return $out;
    }

    /**
     * Nameservers from WHM's Basic Setup plus the ones in Settings.
     * @param string[] $extra
     * @return array<string,true>
     */
    public function nameservers(array $extra): array
    {
        $out = array_fill_keys($extra, true);
        foreach ((array)@file(Config::sysFile('/etc/wwwacct.conf'), FILE_IGNORE_NEW_LINES) as $line) {
            if (is_string($line) && preg_match('/^NS\d?\s+(\S+)/', $line, $m)) {
                $out[strtolower(rtrim($m[1], '.'))] = true;
            }
        }
        return $out;
    }

    /**
     * Traffic per account, this month and last month together, in MB.
     * @return array<string,float>|null null when WHM could not tell
     */
    public function traffic(int $now): ?array
    {
        $out = [];
        try {
            foreach ([$now, (int)strtotime(date('Y-m-01', $now) . ' -1 day')] as $t) {
                $data = $this->api->call('showbw', ['month' => (int)date('n', $t), 'year' => (int)date('Y', $t)]);
                if (empty($data['acct'])) {
                    return null; // "no figures" is not the same as "no traffic"
                }
                foreach ((array)$data['acct'] as $a) {
                    if (is_array($a) && isset($a['user'], $a['totalbytes'])) {
                        $u       = (string)$a['user'];
                        $out[$u] = ($out[$u] ?? 0.0) + (float)$a['totalbytes'] / 1048576;
                    }
                }
            }
        } catch (ScanException $e) {
            error_log('[' . Config::APP_NAME . '] ' . $e->getMessage());
            return null;
        }
        return $out;
    }

    /**
     * When ~/.lastlogin last changed. cPanel only rewrites it when someone logs
     * in from a different IP, so this is a hint and never decides anything.
     * The file belongs to the customer: only its date is read, links are not followed.
     * @return array<string,int>
     */
    public function lastLogins(): array
    {
        $out = [];
        foreach ((array)@file(Config::sysFile('/etc/passwd'), FILE_IGNORE_NEW_LINES) as $line) {
            $p = explode(':', (string)$line);
            if (isset($p[5]) && $p[5] !== '') {
                $st = @lstat(Config::sysFile($p[5] . '/.lastlogin'));
                if ($st !== false && ($st['mode'] & 0170000) === 0100000) {
                    $out[$p[0]] = (int)$st['mtime'];
                }
            }
        }
        return $out;
    }

    /** "512M" => 512.0; null when WHM reports no figure. */
    public static function mb(string $s): ?float
    {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([KMGT]?)/i', trim($s), $m)) {
            return null;
        }
        $f = ['K' => 1 / 1024, '' => 1, 'M' => 1, 'G' => 1024, 'T' => 1048576];
        return (float)$m[1] * $f[strtoupper($m[2])];
    }
}
