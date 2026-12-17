<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * Turns DNS answers into a verdict. It leans towards "in use": a missed orphan
 * wastes disk space, a wrong one costs a customer their website.
 */
final class Classifier
{
    /** Verdict => [group, label]. Only "orphan" means "nothing uses this server". */
    public const VERDICTS = [
        'orphan'   => ['orphan', 'Orphan'],
        'unknown'  => ['review', 'DNS check failed'],
        'proxy'    => ['review', 'Behind a CDN'],
        'traffic'  => ['review', 'Recent traffic'],
        'login'    => ['review', 'Recent login'],
        'new'      => ['review', 'New account'],
        'reseller' => ['review', 'Owns accounts'],
        'active'   => ['inuse', 'Website here'],
        'mail'     => ['inuse', 'Email here'],
        'dns'      => ['inuse', 'Uses our DNS'],
    ];

    /** Published ranges of Cloudflare and Sucuri. More can be added in Settings. */
    private const PROXY_NETS = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        '192.88.134.0/23', '185.93.228.0/22', '66.248.200.0/22', '208.109.0.0/22', '2a02:fe80::/29',
    ];

    private const PROXY_CNAMES = '/\.(cloudflare\.net|quic\.cloud|sucuri\.net|cloudfront\.net|fastly\.net|b-cdn\.net|akamaiedge\.net|edgekey\.net|akamai\.net|impervadns\.net|incapdns\.net|azurefd\.net)$/';

    /** @var array<string,true> */
    private array $ours;
    /** @var array<string,true> */
    private array $nameservers;
    /** @var string[] */
    private array $proxyNets;
    /** @var array<string,array{status:string,data:string[],cname:string[]}> */
    private array $dns = [];

    /**
     * @param array<string,true> $ours
     * @param array<string,true> $nameservers
     * @param string[] $extraProxyNets
     */
    public function __construct(array $ours, array $nameservers, array $extraProxyNets = [])
    {
        $this->ours        = $ours;
        $this->nameservers = $nameservers;
        $this->proxyNets   = array_merge(self::PROXY_NETS, $extraProxyNets);
    }

    /** @param array<string,array{status:string,data:string[],cname:string[]}> $answers */
    public function learn(array $answers): void
    {
        $this->dns += $answers;
    }

    /** True when the name's A or AAAA record is an address of this server. */
    public function pointsHere(string $name): bool
    {
        foreach ($this->ips($name) as $ip) {
            if (isset($this->ours[$ip])) {
                return true;
            }
        }
        return false;
    }

    public function exists(string $name): bool
    {
        return ($this->dns["$name|A"]['status'] ?? '') !== 'nx';
    }

    /** @return string[] hosts in the MX and NS answers for a domain */
    public function hosts(string $domain): array
    {
        return array_values(array_filter(
            array_merge($this->dns["$domain|MX"]['data'] ?? [], $this->dns["$domain|NS"]['data'] ?? []),
            [Net::class, 'isHost']
        ));
    }

    /** @return array{0:string,1:string} [status, detail] */
    public function domain(string $d): array
    {
        if ($this->pointsHere($d)) {
            return ['here', 'points to this server'];
        }
        if ($this->pointsHere("www.$d")) {
            return ['here', 'points to this server (www)'];
        }
        foreach ($this->dns["$d|MX"]['data'] ?? [] as $mx) {
            if ($this->pointsHere($mx)) {
                return ['mail', "gets its email here (MX $mx)"];
            }
        }
        if ($this->pointsHere("mail.$d")) {
            return ['mail', "still uses mail.$d on this server"];
        }
        foreach ($this->dns["$d|NS"]['data'] ?? [] as $ns) {
            if (isset($this->nameservers[$ns]) || $this->pointsHere($ns)) {
                return ['dns', "uses our nameserver $ns"];
            }
        }
        $failed = $this->failure($d);
        if ($failed !== '') {
            return ['unknown', $failed];
        }
        // A private nameserver can exist only as a record at the registrar, with
        // no address in DNS. It may well be this server, so do not guess.
        $ns = array_filter($this->dns["$d|NS"]['data'] ?? [], [Net::class, 'isHost']);
        if ($ns !== [] && array_filter($ns, [$this, 'ips']) === []) {
            return ['unknown', 'uses nameserver ' . reset($ns) . ', which has no address in DNS'];
        }
        if ($this->isProxied($d) || $this->isProxied("www.$d")) {
            return ['proxy', 'is behind a CDN, which hides the real server'];
        }
        if (!$this->exists($d)) {
            return ['nx', 'does not exist in DNS (expired or never registered)'];
        }
        $ips = $this->ips($d) ?: $this->ips("www.$d");
        return $ips === []
            ? ['none', 'has no website address in DNS']
            : ['elsewhere', 'points to ' . implode(', ', array_slice($ips, 0, 3))];
    }

    /**
     * @param array<string,array{0:string,1:string}> $domains
     * @param array{traffic:?float,age_days:?int,owns:int,login_days:?int} $facts
     * @param array<string,mixed> $settings
     * @return array{0:string,1:string} [verdict, reason]
     */
    public static function account(array $domains, array $facts, array $settings): array
    {
        $by = [];
        foreach ($domains as $name => $r) {
            $by[$r[0]] = $by[$r[0]] ?? $name . ' ' . $r[1];
        }
        foreach (['here' => 'active', 'mail' => 'mail', 'dns' => 'dns'] as $status => $verdict) {
            if (isset($by[$status])) {
                return [$verdict, $by[$status]];
            }
        }
        $mb   = $facts['traffic'];
        $busy = $mb !== null && $mb >= $settings['traffic_mb'];
        $used = round((float)$mb, 1) . ' MB of traffic this month and last';
        if (isset($by['proxy']) && $busy) {
            return ['active', $by['proxy'] . ", but the account had $used"];
        }
        if (isset($by['unknown'])) {
            return ['unknown', $by['unknown']];
        }
        if (isset($by['proxy'])) {
            return ['proxy', $by['proxy']];
        }
        if ($domains === []) {
            return ['unknown', 'No domain of this account could be checked'];
        }
        if ($facts['owns'] > 0) {
            return ['reseller', 'Reseller that owns ' . $facts['owns'] . ' other account(s)'];
        }
        if ($facts['age_days'] !== null && $facts['age_days'] < $settings['new_days']) {
            return ['new', 'Created ' . $facts['age_days'] . ' day(s) ago, so the domain may not be pointed here yet'];
        }
        if ($mb === null) {
            return ['traffic', 'DNS points elsewhere, but WHM gave no traffic figures to confirm it'];
        }
        if ($busy) {
            return ['traffic', "DNS points elsewhere, but the account had $used"];
        }
        // The domain is gone, but someone still opens cPanel: perhaps for files,
        // databases or a backup.
        $login = $facts['login_days'];
        if ($login !== null && $login < $settings['login_days']) {
            return ['login', 'No domain uses this server, but someone logged in to cPanel ' . ($login === 0 ? 'today' : "$login day(s) ago")];
        }
        $first = (string)array_key_first($domains);
        return ['orphan', $first . ' ' . $domains[$first][1]];
    }

    /** @return string[] */
    private function ips(string $name): array
    {
        return array_merge($this->dns["$name|A"]['data'] ?? [], $this->dns["$name|AAAA"]['data'] ?? []);
    }

    private function isProxied(string $name): bool
    {
        foreach (['A', 'AAAA'] as $t) {
            foreach ($this->dns["$name|$t"]['cname'] ?? [] as $cname) {
                if (preg_match(self::PROXY_CNAMES, $cname)) {
                    return true;
                }
            }
        }
        foreach ($this->ips($name) as $ip) {
            if (Net::inAny($ip, $this->proxyNets)) {
                return true;
            }
        }
        return false;
    }

    /** Why this domain cannot be judged, or '' when every lookup was answered. */
    private function failure(string $d): string
    {
        $names = array_merge([$d, "www.$d", "mail.$d"], $this->hosts($d));
        $keys  = ["$d|MX", "$d|NS"];
        foreach ($names as $n) {
            array_push($keys, "$n|A", "$n|AAAA");
        }
        foreach ($keys as $k) {
            $s = $this->dns[$k]['status'] ?? 'ok';
            if ($s === 'servfail' || $s === 'timeout') {
                return $s === 'servfail' ? 'has broken DNS (its nameservers give errors)' : 'could not be looked up (DNS timed out)';
            }
        }
        return '';
    }
}
