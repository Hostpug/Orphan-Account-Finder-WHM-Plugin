<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * Looks up many names at once over UDP.
 *
 * It asks public resolvers directly on purpose. The server's own resolver may
 * answer from the DNS zones stored on this server, and those still say "here"
 * after a customer has moved away, which is exactly what we want to detect.
 */
final class DnsClient
{
    private const TYPES     = ['A' => 1, 'NS' => 2, 'MX' => 15, 'AAAA' => 28];
    private const IN_FLIGHT = 60;
    private const MAX_TRIES = 4;

    /** @var string[] "ip", "ip:port" or an IPv6 address */
    private array $resolvers;
    private float $timeout;

    /** @param string[] $resolvers */
    public function __construct(array $resolvers, float $timeout = 2.5)
    {
        $this->resolvers = array_values($resolvers);
        $this->timeout   = $timeout;
    }

    /**
     * @param array<int,array{0:string,1:string}> $queries [name, type]
     * @return array<string,array{status:string,data:string[],cname:string[]}>
     *         keyed "name|TYPE"; status is ok, nx (name does not exist),
     *         servfail or timeout. "ok" with no data: the name has no such record.
     */
    public function resolve(array $queries): array
    {
        $jobs = [];
        foreach ($queries as [$name, $type]) {
            $key        = "$name|$type";
            $jobs[$key] = ['key' => $key, 'name' => $name, 'type' => $type, 'tries' => 0, 'last' => 'timeout', 'sock' => count($jobs)];
        }
        if ($jobs === []) {
            return [];
        }
        $queue = new \SplQueue();
        foreach ($jobs as $job) {
            $queue->enqueue($job);
        }
        $socks   = $this->connect();
        $open    = []; // query id => job
        $results = [];

        while (!$queue->isEmpty() || $open !== []) {
            while (!$queue->isEmpty() && count($open) < self::IN_FLIGHT) {
                $job = $queue->dequeue();
                do {
                    $id = random_int(0, 65535);
                } while (isset($open[$id]));
                $job['sock']  = ($job['sock'] + 1) % count($socks); // a retry goes to the next resolver
                $job['until'] = microtime(true) + $this->timeout;
                $job['tries']++;
                @fwrite($socks[$job['sock']], self::packet($id, $job['name'], self::TYPES[$job['type']]));
                $open[$id] = $job;
            }

            $read  = $socks;
            $write = null;
            $exc   = null;
            if (@stream_select($read, $write, $exc, 0, 200000)) {
                foreach ($read as $si => $s) {
                    while (($pkt = (string)@stream_socket_recvfrom($s, 8192)) !== '') {
                        $id  = strlen($pkt) >= 12 ? (ord($pkt[0]) << 8) | ord($pkt[1]) : -1;
                        $job = $open[$id] ?? null;
                        if ($job === null || $job['sock'] !== $si) {
                            continue;
                        }
                        $ans = self::parse($pkt, $job['name'], self::TYPES[$job['type']]);
                        if ($ans === null) {
                            continue; // not an answer to this question
                        }
                        unset($open[$id]);
                        if ($ans['status'] === 'servfail' && $job['tries'] < self::MAX_TRIES) {
                            $job['last'] = 'servfail';
                            $queue->enqueue($job);
                        } else {
                            $results[$job['key']] = $ans;
                        }
                    }
                }
            }
            $now = microtime(true);
            foreach ($open as $id => $job) {
                if ($job['until'] >= $now) {
                    continue;
                }
                unset($open[$id]);
                if ($job['tries'] < self::MAX_TRIES) {
                    $queue->enqueue($job);
                } else {
                    $results[$job['key']] = ['status' => $job['last'], 'data' => [], 'cname' => []];
                }
            }
        }
        array_map('fclose', $socks);
        return $results;
    }

    /** @return resource[] */
    private function connect(): array
    {
        $socks = [];
        foreach ($this->resolvers as $r) {
            if (filter_var($r, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $r = "[$r]:53";
            } elseif (strpos($r, ':') === false) {
                $r = "$r:53";
            }
            $s = @stream_socket_client('udp://' . $r, $no, $err, 5);
            if ($s !== false) {
                stream_set_blocking($s, false);
                $socks[] = $s;
            }
        }
        if ($socks === []) {
            throw new ScanException('Could not open a connection to any DNS resolver.');
        }
        return $socks;
    }

    public static function packet(int $id, string $name, int $type): string
    {
        $q = '';
        foreach (explode('.', $name) as $label) {
            $q .= chr(strlen($label)) . $label;
        }
        // Recursion desired; one question; one EDNS record allowing 1232-byte answers.
        return pack('n6', $id, 0x0100, 1, 0, 0, 1) . $q . "\0" . pack('n2', $type, 1)
            . "\0" . pack('n2Nn', 41, 1232, 0, 0);
    }

    /** @return array{status:string,data:string[],cname:string[]}|null null: not an answer to this question */
    public static function parse(string $p, string $name, int $type): ?array
    {
        if (strlen($p) < 12) {
            return null;
        }
        $bad = ['status' => 'servfail', 'data' => [], 'cname' => []];
        $h   = unpack('nid/nflags/nqd/nan', $p);
        if (!($h['flags'] & 0x8000) || $h['qd'] !== 1) {
            return null;
        }
        $asked = false;
        try {
            $o     = 12;
            $asked = self::name($p, $o) === $name && unpack('n', self::take($p, $o, 4))[1] === $type;
            if (!$asked) {
                return null;
            }
            $rcode = $h['flags'] & 0x0f;
            if ($rcode !== 0 && $rcode !== 3) {
                return $bad;
            }
            $out = ['status' => $rcode === 3 ? 'nx' : 'ok', 'data' => [], 'cname' => []];
            for ($i = 0; $i < $h['an']; $i++) {
                self::name($p, $o);
                $rr    = unpack('ntype/nclass/Nttl/nlen', self::take($p, $o, 10));
                $start = $o;
                $rdata = self::take($p, $o, $rr['len']);
                if ($rr['type'] === 5) {
                    $out['cname'][] = self::name($p, $start);
                } elseif ($rr['type'] === $type && ($type === 1 || $type === 28)) {
                    $ip = @inet_ntop($rdata);
                    if ($ip !== false) {
                        $out['data'][] = $ip;
                    }
                } elseif ($rr['type'] === $type) {
                    $start += $type === 15 ? 2 : 0; // skip the MX priority
                    $host   = self::name($p, $start);
                    if ($host !== '') { // "MX 0 ." means "no email"
                        $out['data'][] = $host;
                    }
                }
            }
            // Cut short with nothing usable: never read that as "no records".
            return ($h['flags'] & 0x0200) && $out['data'] === [] ? $bad : $out;
        } catch (\UnexpectedValueException $e) {
            return $asked ? $bad : null;
        }
    }

    private static function take(string $p, int &$o, int $len): string
    {
        if ($o + $len > strlen($p)) {
            throw new \UnexpectedValueException('short packet');
        }
        $s  = (string)substr($p, $o, $len);
        $o += $len;
        return $s;
    }

    private static function name(string $p, int &$o): string
    {
        $labels = [];
        $pos    = $o;
        $end    = null;
        for ($i = 0; $i < 140; $i++) {
            $len = ord(self::take($p, $pos, 1));
            if ($len === 0) {
                $o = $end ?? $pos;
                return strtolower(implode('.', $labels));
            }
            if (($len & 0xc0) === 0xc0) {
                $lo  = ord(self::take($p, $pos, 1));
                $end = $end ?? $pos;
                $pos = (($len & 0x3f) << 8) | $lo;
            } elseif ($len > 63) {
                break;
            } else {
                // Names come from outside: keep only harmless characters.
                $labels[] = (string)preg_replace('/[^A-Za-z0-9_*-]/', '?', self::take($p, $pos, $len));
            }
        }
        throw new \UnexpectedValueException('bad name');
    }
}
