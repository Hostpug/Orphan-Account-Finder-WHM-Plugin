<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * The scan results as the page shows them: split into tabs, then searched,
 * filtered, sorted and cut into pages here, so a server with thousands of
 * accounts sends only one page of rows to the browser.
 */
final class Listing
{
    public const PER_PAGE = [25, 50, 100, 200];
    public const SORTS    = ['user' => 'domain', 'disk' => 'disk_mb', 'traffic' => 'traffic_mb', 'created' => 'created', 'login' => 'last_login'];
    /** Sort keys of the Resellers tab, which lists owners instead of accounts. */
    public const OWNER_SORTS = ['user' => 'owner', 'accounts' => 'accounts', 'orphans' => 'orphans', 'confirmed' => 'confirmed', 'disk' => 'orphan_mb', 'total' => 'total_mb'];
    private const DEFAULTS = ['tab' => 'orphan', 'owner' => '', 'q' => '', 'status' => '', 'sort' => 'disk', 'dir' => 'desc', 'p' => 1, 'per' => 50];

    /** @var array<string,mixed> */
    public array $settings;
    /** @var array<string,mixed> the last good scan, without its accounts; [] before the first one */
    public array $scan;
    /** @var array<string,mixed> */
    public array $lastRun;
    /** @var array<string,array<string,array<string,mixed>>> tab => user => account */
    public array $groups;
    /** @var array{tab:string,owner:string,q:string,status:string,sort:string,dir:string,p:int,per:int} */
    public array $params;

    /** @param array<string,mixed> $query the raw query string values */
    public function __construct(Store $store, array $query = [])
    {
        $state          = $store->state();
        $this->settings = $state['settings'];
        $this->lastRun  = $store->read('status.json');
        $this->scan     = $store->read('results.json');
        $this->groups   = array_fill_keys(array_keys(View::TABS), []);
        foreach ((array)($this->scan['accounts'] ?? []) as $u => $a) {
            // A different creation date means a new account took over the username.
            $kept       = isset($state['keep'][$u]) && $state['keep'][$u]['created'] === $a['created'];
            $a['note']  = $kept ? (string)$state['keep'][$u]['note'] : '';
            $a['state'] = $a['verdict'] !== 'orphan' ? $a['verdict'] : ($this->confirmed($a) ? 'confirmed' : 'watching');
            $this->groups[$kept ? 'kept' : Classifier::VERDICTS[$a['verdict']][0]][$u] = $a;
        }
        unset($this->scan['accounts']);
        $this->params = $this->clean($query);
    }

    /** @return array<string,string> status filter => label, for the current tab */
    public function statuses(): array
    {
        if ($this->params['tab'] === 'orphan') {
            return ['confirmed' => 'Confirmed', 'watching' => 'Watching'];
        }
        $out = [];
        foreach (Classifier::VERDICTS as $k => $v) {
            if ($v[0] === $this->params['tab']) {
                $out[$k] = $v[1];
            }
        }
        return $out;
    }

    /**
     * Every account that matches the search and filter, sorted.
     * @return array<string,array<string,mixed>>
     */
    public function rows(): array
    {
        $q      = $this->params['q'];
        $status = $this->params['status'];
        $owner  = $this->params['owner'];
        $rows   = array_filter($this->groups[$this->params['tab']] ?? [], function (array $a, $u) use ($q, $status, $owner): bool {
            if (($status !== '' && $a['state'] !== $status) || ($owner !== '' && $a['owner'] !== $owner)) {
                return false;
            }
            return $q === '' || stripos(implode("\n", array_merge([$u, $a['domain'], $a['owner'], $a['email'], $a['plan']], array_keys($a['domains']))), $q) !== false;
        }, ARRAY_FILTER_USE_BOTH);
        return $this->sorted($rows, self::SORTS[$this->params['sort']]);
    }

    /** How many accounts a tab holds, for one owner when that filter is on. */
    public function count(string $tab): int
    {
        $owner = $this->params['owner'];
        return $owner === '' ? count($this->groups[$tab]) : count(array_keys(array_column($this->groups[$tab], 'owner'), $owner, true));
    }

    /**
     * Totals for every owner of accounts (the resellers, and root), before any search.
     * Kept accounts count as accounts but not as orphans.
     * @return array<string,array<string,mixed>>
     */
    public function owners(): array
    {
        $out = $own = [];
        foreach ($this->groups as $tab => $accounts) {
            foreach ($accounts as $u => $a) {
                $own[$u] = $a;
                $o       = $a['owner'];
                $out[$o] = $out[$o] ?? ['owner' => $o, 'domain' => '', 'email' => '', 'suspended' => false, 'accounts' => 0, 'orphans' => 0, 'confirmed' => 0, 'orphan_mb' => 0.0, 'confirmed_mb' => 0.0, 'total_mb' => 0.0];
                $mb      = (float)$a['disk_mb'];
                $out[$o]['accounts']++;
                $out[$o]['total_mb'] += $mb;
                if ($tab === 'orphan') {
                    $out[$o]['orphans']++;
                    $out[$o]['orphan_mb'] += $mb;
                    if ($a['state'] === 'confirmed') {
                        $out[$o]['confirmed']++;
                        $out[$o]['confirmed_mb'] += $mb;
                    }
                }
            }
        }
        foreach ($out as $o => $r) {
            if (isset($own[$o])) {
                $out[$o] = ['domain' => $own[$o]['domain'], 'email' => $own[$o]['email'], 'suspended' => $own[$o]['suspended']] + $r;
            }
        }
        return $out;
    }

    /**
     * The owners that match the search, sorted.
     * @return array<string,array<string,mixed>>
     */
    public function ownerRows(): array
    {
        $q = $this->params['q'];
        return $this->sorted(array_filter($this->owners(), function (array $r) use ($q): bool {
            return $q === '' || stripos($r['owner'] . "\n" . $r['domain'] . "\n" . $r['email'], $q) !== false;
        }), self::OWNER_SORTS[$this->params['sort']]);
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     * @return array<string,array<string,mixed>>
     */
    private function sorted(array $rows, string $key): array
    {
        $sign = $this->params['dir'] === 'asc' ? 1 : -1;
        uksort($rows, function ($x, $y) use ($rows, $key, $sign): int {
            $a = $rows[$x][$key];
            $b = $rows[$y][$key];
            if (($a === null) !== ($b === null)) {
                return $a === null ? 1 : -1; // unknown values always come last
            }
            return $sign * ($a <=> $b) ?: strcmp((string)$x, (string)$y);
        });
        return $rows;
    }

    /** Link to this list with some values changed; leaves out the defaults. */
    public function url(array $change = []): string
    {
        $p = array_merge($this->params, $change);
        return 'app.cgi?' . http_build_query(array_filter($p, function ($v, $k): bool {
            return $k === 'tab' || !array_key_exists($k, self::DEFAULTS) || $v !== self::DEFAULTS[$k];
        }, ARRAY_FILTER_USE_BOTH));
    }

    /** @param array<string,mixed> $a */
    private function confirmed(array $a): bool
    {
        return $a['since'] !== null && time() - (int)$a['since'] >= (int)$this->settings['confirm_days'] * 86400;
    }

    /**
     * @param array<string,mixed> $query
     * @return array{tab:string,owner:string,q:string,status:string,sort:string,dir:string,p:int,per:int}
     */
    private function clean(array $query): array
    {
        $v = function (string $k) use ($query): string {
            return isset($query[$k]) && is_string($query[$k]) ? $query[$k] : '';
        };
        $p           = self::DEFAULTS;
        $p['tab']    = isset(View::TABS[$v('tab')]) || $v('tab') === 'resellers' ? $v('tab') : $p['tab'];
        $p['owner']  = $p['tab'] !== 'resellers' && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $v('owner')) ? $v('owner') : '';
        $p['q']      = substr(trim($v('q')), 0, 100);
        $p['sort']   = isset(($p['tab'] === 'resellers' ? self::OWNER_SORTS : self::SORTS)[$v('sort')]) ? $v('sort') : $p['sort'];
        $p['dir']    = $v('dir') === 'asc' ? 'asc' : 'desc';
        $p['p']      = max(1, (int)$v('p'));
        $p['per']    = in_array((int)$v('per'), self::PER_PAGE, true) ? (int)$v('per') : $p['per'];
        $this->params = $p;
        $p['status'] = isset($this->statuses()[$v('status')]) ? $v('status') : '';
        return $p;
    }
}
