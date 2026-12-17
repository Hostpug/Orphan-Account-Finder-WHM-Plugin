<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/** One full scan. It reads the server and DNS, and writes only its own results. */
final class Scanner
{
    private Store $store;
    private Server $server;
    private DnsClient $dns;

    public function __construct(Store $store, Server $server, DnsClient $dns)
    {
        $this->store  = $store;
        $this->server = $server;
        $this->dns    = $dns;
    }

    /** Returns false when another scan is already running. */
    public function run(?int $now = null): bool
    {
        $lock = $this->store->scanLock();
        if ($lock === null) {
            return false;
        }
        $now = $now ?? time();
        try {
            $this->store->write('results.json', $this->scan($now));
            $this->store->write('status.json', ['ok' => true, 'time' => $now, 'error' => '']);
        } catch (\Throwable $e) {
            $msg = $e instanceof ScanException ? $e->getMessage() : 'Unexpected error, see error.log.';
            $this->store->write('status.json', ['ok' => false, 'time' => $now, 'error' => $msg]);
            throw $e;
        } finally {
            fclose($lock);
        }
        return true;
    }

    /** @return array<string,mixed> */
    private function scan(int $now): array
    {
        $began    = microtime(true);
        $settings = $this->store->state()['settings'];
        $accounts = $this->server->accounts();
        $listed   = $this->server->domains();
        $ours     = $this->server->addresses($accounts, $settings['extra_ips']);
        $cls      = new Classifier($ours, $this->server->nameservers($settings['nameservers']), $settings['proxy_nets']);

        $domains = [];
        $skipped = [];
        $all     = [];
        foreach ($accounts as $u => $a) {
            $domains[$u] = $skipped[$u] = [];
            // Main domain first: it is the one named in the reason.
            foreach (array_unique(array_merge([$a['domain']], $listed[$u] ?? [])) as $d) {
                if (Net::isHost($d)) {
                    $domains[$u][] = $all[$d] = $d;
                } else {
                    $skipped[$u][] = $d;
                }
            }
        }

        // Step 1: where does every domain point?
        $answers = $this->dns->resolve(self::addressQueries($all));
        $silent  = 0;
        foreach ($all as $d) {
            $silent += $answers["$d|A"]['status'] === 'timeout' ? 1 : 0;
        }
        if ($silent > count($all) / 2) {
            throw new ScanException("$silent of " . count($all) . ' DNS lookups got no answer. Check that the firewall allows outgoing UDP port 53 to ' . implode(' and ', $settings['resolvers']) . '.');
        }
        $cls->learn($answers);

        // Step 2: for accounts with no domain here, look at www, mail, MX and nameservers.
        $queries = [];
        $check   = [];
        foreach ($domains as $list) {
            if (array_filter($list, [$cls, 'pointsHere']) !== []) {
                continue;
            }
            foreach ($list as $d) {
                if ($d[0] === '*' || !$cls->exists($d)) {
                    continue; // nothing can exist below a name that does not exist
                }
                $check[] = $d;
                array_push($queries, [$d, 'MX'], [$d, 'NS'], ...self::addressQueries(array_filter(["www.$d", "mail.$d"], [Net::class, 'isHost'])));
            }
        }
        $cls->learn($this->dns->resolve($queries));
        $hosts = [];
        foreach ($check as $d) {
            foreach ($cls->hosts($d) as $h) {
                $hosts[$h] = $h;
            }
        }
        $cls->learn($this->dns->resolve(self::addressQueries($hosts)));

        // Step 3: verdicts.
        $traffic = $this->server->traffic($now);
        $logins  = $this->server->lastLogins();
        $owns    = [];
        foreach ($accounts as $u => $a) {
            if ($a['owner'] !== (string)$u) {
                $owns[$a['owner']] = ($owns[$a['owner']] ?? 0) + 1;
            }
        }
        $before = (array)($this->store->read('results.json')['accounts'] ?? []);
        $out    = [];
        foreach ($accounts as $u => $a) {
            $list = [];
            foreach ($domains[$u] as $d) {
                $list[$d] = $cls->domain($d);
            }
            foreach ($skipped[$u] as $d) {
                $list[$d] = ['unknown', 'is not a name that can be looked up'];
            }
            $mb = $traffic === null ? null : round($traffic[$u] ?? 0.0, 1);
            [$verdict, $reason] = Classifier::account($list, [
                'traffic'  => $mb,
                'age_days' => $a['created'] > 0 ? max(0, intdiv($now - $a['created'], 86400)) : null,
                'owns'     => $owns[$u] ?? 0,
                'login_days' => isset($logins[$u]) ? max(0, intdiv($now - $logins[$u], 86400)) : null,
            ], $settings);

            // How long it has been an orphan. A failed lookup proves nothing either
            // way, so it keeps the date; any other verdict clears it. A different
            // creation date means the username was reused.
            $old   = (array)($before[$u] ?? []);
            $since = ($old['created'] ?? null) === $a['created'] ? ($old['since'] ?? null) : null;
            if ($verdict === 'orphan') {
                $since = $since ?? $now;
            } elseif ($verdict !== 'unknown') {
                $since = null;
            }
            unset($a['ips']);
            $out[$u] = $a + [
                'verdict'    => $verdict,
                'reason'     => $reason,
                'domains'    => $list,
                'traffic_mb' => $mb,
                'last_login' => $logins[$u] ?? null,
                'since'      => $since,
            ];
        }
        return [
            'time'     => $now,
            'seconds'  => round(microtime(true) - $began, 1),
            'ips'      => array_keys($ours),
            'checked'  => count($all),
            'accounts' => $out,
        ];
    }

    /**
     * @param string[] $names
     * @return array<int,array{0:string,1:string}>
     */
    private static function addressQueries(array $names): array
    {
        $q = [];
        foreach ($names as $n) {
            $q[] = [$n, 'A'];
            $q[] = [$n, 'AAAA'];
        }
        return $q;
    }
}
