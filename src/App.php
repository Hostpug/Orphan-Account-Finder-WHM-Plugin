<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/** Turns a WHM request into a page. Root only. */
final class App
{
    public static function run(): void
    {
        $req  = Request::fromGlobals();
        $user = (string)(getenv('REMOTE_USER') ?: '');
        if ($user === 'root' && $req->get('view') === 'csv') {
            try {
                self::sendCsv(new Listing(new Store(Config::dataDir()), $req->query));
                return;
            } catch (\Throwable $e) {
                error_log('[' . Config::APP_NAME . '] csv: ' . $e->getMessage());
            }
        }
        Response::send(self::handle($req, $user, (string)(getenv('cp_security_token') ?: '')));
    }

    public static function handle(Request $req, string $user, string $session): string
    {
        try {
            // cpsrvd sets REMOTE_USER after the WHM login. The list covers every
            // customer on the server, so resellers never get in.
            if ($user !== 'root') {
                return View::message('Not available', 'Only the root user can open this tool.');
            }
            $store = new Store(Config::dataDir());
            ini_set('log_errors', '1');
            ini_set('error_log', $store->dir() . '/error.log');
            $csrf  = new Csrf(Csrf::loadSecret($store->dir()), $user, $session);
            $view  = $req->get('view', 'list');
            $flash = null;
            $form  = null;
            if ($req->method === 'POST') {
                try {
                    if (!$csrf->verify($req->post('csrf'))) {
                        throw new UserError('This form has expired. Please try again.');
                    }
                    $flash = ['ok', self::act($store, $req)];
                } catch (UserError $e) {
                    $flash = ['err', $e->getMessage()];
                    $form  = $req->body;
                }
            }
            return View::render(new Listing($store, $req->query), $store->scanRunning(), $view, $csrf->token(), $flash, $form);
        } catch (\Throwable $e) {
            error_log('[' . Config::APP_NAME . '] ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            return View::message('Something went wrong', 'The error was written to ' . Config::dataDir() . '/error.log.');
        }
    }

    private static function act(Store $store, Request $req): string
    {
        switch ($req->post('action')) {
            case 'scan':
                if ($store->scanRunning()) {
                    return 'A scan is already running.';
                }
                self::startScan();
                return 'Scan started. This page reloads when it finishes.';

            case 'keep':
                $user    = $req->post('user');
                $account = $store->read('results.json')['accounts'][$user] ?? null;
                if ($account === null) {
                    throw new UserError('That account is not in the last scan.');
                }
                $note = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $req->post('note')));
                $note = (string)preg_replace('/^(.{0,200}).*$/us', '$1', $note);
                $store->update(function (array $s) use ($user, $note, $account): array {
                    $s['keep'][$user] = ['note' => $note, 'time' => time(), 'created' => $account['created']];
                    return $s;
                });
                return "$user is on the Kept list and no longer counts as an orphan.";

            case 'unkeep':
                $user = $req->post('user');
                $store->update(function (array $s) use ($user): array {
                    unset($s['keep'][$user]);
                    return $s;
                });
                return "$user was taken off the Kept list.";

            case 'settings':
                $new = self::settings($req);
                $store->update(function (array $s) use ($new): array {
                    $s['settings'] = $new;
                    return $s;
                });
                return 'Settings saved. They apply from the next scan.';
        }
        throw new UserError('Unknown action.');
    }

    /** @return array<string,mixed> */
    private static function settings(Request $req): array
    {
        $out = [];
        foreach (['confirm_days' => [0, 365], 'new_days' => [0, 365], 'traffic_mb' => [1, 100000], 'login_days' => [0, 3650]] as $k => [$min, $max]) {
            $v = trim($req->post($k));
            if (!preg_match('/^\d{1,6}$/', $v) || (int)$v < $min || (int)$v > $max) {
                throw new UserError(View::FIELDS[$k][0] . " must be a whole number from $min to $max.");
            }
            $out[$k] = (int)$v;
        }
        $isIp   = function (string $s): bool { return Net::ip($s) !== ''; };
        $checks = ['extra_ips' => $isIp, 'resolvers' => $isIp, 'proxy_nets' => [Net::class, 'isCidr'], 'nameservers' => [Net::class, 'isHost']];
        foreach ($checks as $k => $ok) {
            $out[$k] = [];
            foreach (preg_split('/[\s,]+/', strtolower($req->post($k)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
                if (!$ok($item)) {
                    throw new UserError(View::FIELDS[$k][0] . ': "' . $item . '" is not valid.');
                }
                $out[$k][] = $item;
            }
            $out[$k] = array_values(array_unique($out[$k]));
        }
        if ($out['resolvers'] === []) {
            throw new UserError('Enter at least one DNS resolver.');
        }
        return $out;
    }

    /** Starts the scan on its own, so it goes on after the page has loaded. */
    private static function startScan(): void
    {
        if (getenv('GHO_NO_SPAWN') === '1') {
            return; // test suite
        }
        $cmd  = 'nohup ' . escapeshellarg(Config::phpBinary()) . ' ' . escapeshellarg(Config::appDir() . '/bin/scan.php') . ' >/dev/null 2>&1 &';
        $null = Config::nullDevice();
        $p    = proc_open(['/bin/sh', '-c', $cmd], [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        if (!is_resource($p)) {
            throw new UserError('The scan could not be started.');
        }
        proc_close($p);
        usleep(700000); // give it time to take the lock, so the page shows "running"
    }

    private static function sendCsv(Listing $list): void
    {
        $csv = self::csv($list);
        foreach (['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="genhost-' . $list->params['tab'] . ($list->params['tab'] === 'resellers' ? '-' : '-accounts-') . ($list->params['owner'] !== '' ? $list->params['owner'] . '-' : '') . date('Ymd') . '.csv"', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'] as $k => $v) {
            PHP_SAPI === 'cli' ? print("$k: $v\r\n") : header("$k: $v");
        }
        if (PHP_SAPI === 'cli') {
            echo "\r\n";
        }
        echo $csv;
    }

    /** Every account that matches the current search and filter, not just one page. */
    public static function csv(Listing $list): string
    {
        $h = fopen('php://temp', 'w+');
        // A cell that starts like a formula would run in Excel.
        $put = function (array $row) use ($h): void {
            fputcsv($h, array_map(function (string $v): string { return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; }, $row), ',', '"', '');
        };
        if ($list->params['tab'] === 'resellers') {
            $put(['Reseller', 'Main domain', 'Contact email', 'Accounts', 'Orphans', 'Confirmed orphans', 'Orphan disk MB', 'Confirmed orphan disk MB', 'Total disk MB']);
            foreach ($list->ownerRows() as $r) {
                $put([$r['owner'], $r['domain'], $r['email'], (string)$r['accounts'], (string)$r['orphans'], (string)$r['confirmed'], (string)round($r['orphan_mb'], 1), (string)round($r['confirmed_mb'], 1), (string)round($r['total_mb'], 1)]);
            }
            rewind($h);
            return (string)stream_get_contents($h);
        }
        $put(['Username', 'Main domain', 'Status', 'Reason', 'Orphan since', 'Disk MB', 'Traffic MB (this month + last)', 'Created', 'Last login from a new IP', 'Suspended', 'Owner', 'Package', 'Contact email', 'All domains', 'Keep note']);
        foreach ($list->rows() as $u => $a) {
            $day = function ($t): string { return $t ? date('Y-m-d', (int)$t) : ''; };
            $row = [(string)$u, $a['domain'], $a['verdict'] === 'orphan' ? 'Orphan (' . $a['state'] . ')' : Classifier::VERDICTS[$a['verdict']][1], $a['reason'], $day($a['since']), (string)$a['disk_mb'], (string)$a['traffic_mb'],
                $day($a['created']), $day($a['last_login']), $a['suspended'] ? 'yes' : 'no', $a['owner'], $a['plan'], $a['email'], implode(' ', array_keys($a['domains'])), $a['note']];
            $put($row);
        }
        rewind($h);
        return (string)stream_get_contents($h);
    }
}
