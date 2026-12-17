<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/** HTML output. Every value from outside passes through h(). */
final class View
{
    public const TABS = [
        'orphan' => ['Orphans', 'No domain, email or DNS of these accounts uses this server, and they had almost no traffic.'],
        'review' => ['Needs review', 'The scan could not be sure about these. Check them by hand before you decide.'],
        'inuse'  => ['In use', 'At least one domain still uses this server for its website, email or DNS. Leave these alone.'],
        'kept'   => ['Kept', 'You marked these to keep, whatever their DNS says.'],
    ];

    /** Setting => [label, hint] */
    public const FIELDS = [
        'confirm_days' => ['Days before an orphan is confirmed', 'The account must look like an orphan for this long. Protects customers who are in the middle of a DNS change.'],
        'new_days'     => ['New account period (days)', 'Younger accounts go to Needs review, because the customer may not have pointed the domain yet.'],
        'traffic_mb'   => ['Traffic that counts as use (MB)', 'This month and last month together: web, email and FTP. At or above this, an account is not called an orphan.'],
        'extra_ips'    => ['Extra server IPs', 'Addresses that also lead to this server but WHM does not list, such as a load balancer or a DDoS protection IP.'],
        'nameservers'  => ['Extra nameservers of ours', 'For example ns3.example.com. The ones in WHM Basic Setup are already included.'],
        'proxy_nets'   => ['Extra CDN networks', 'In the form 203.0.113.0/24. Cloudflare and Sucuri are already included.'],
        'resolvers'    => ['DNS resolvers', 'Use public resolvers. This server\'s own one may answer from old zones stored here.'],
    ];

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Accounts of one tab, biggest first.
     * @return array<string,array<string,mixed>>
     */
    public static function rows(Store $store, string $tab): array
    {
        $rows = self::group($store)[$tab] ?? [];
        uasort($rows, function (array $a, array $b): int {
            return ($b['disk_mb'] ?? 0) <=> ($a['disk_mb'] ?? 0);
        });
        return $rows;
    }

    /** @return array<string,array<string,array<string,mixed>>> tab => user => account */
    private static function group(Store $store): array
    {
        $keep = $store->state()['keep'];
        $out  = array_fill_keys(array_keys(self::TABS), []);
        foreach ((array)($store->read('results.json')['accounts'] ?? []) as $u => $a) {
            // A different creation date means a new account took over the username.
            $kept      = isset($keep[$u]) && $keep[$u]['created'] === $a['created'];
            $a['note'] = $kept ? (string)$keep[$u]['note'] : '';
            $out[$kept ? 'kept' : Classifier::VERDICTS[$a['verdict']][0]][$u] = $a;
        }
        return $out;
    }

    /**
     * @param array{0:string,1:string}|null $flash
     * @param array<string,mixed>|null $form values of a refused form
     */
    public static function render(Store $store, string $view, string $tab, string $csrf, ?array $flash, ?array $form): string
    {
        $tab     = isset(self::TABS[$tab]) ? $tab : 'orphan';
        $groups  = self::group($store);
        $running = $store->scanRunning();
        $nav     = '';
        foreach (self::TABS as $k => $t) {
            $nav .= '<a href="app.cgi?tab=' . $k . '"' . ($view !== 'settings' && $k === $tab ? ' class="on" aria-current="page"' : '') . '>' . $t[0] . ' <span class="n">' . count($groups[$k]) . '</span></a>';
        }
        $nav .= '<a href="app.cgi?view=settings"' . ($view === 'settings' ? ' class="on" aria-current="page"' : '') . '>Settings</a>';

        $msg = $flash === null ? '' : '<div class="msg ' . ($flash[0] === 'ok' ? 'ok' : 'err') . '" role="status">' . self::h($flash[1]) . '</div>';
        $scan = '<form method="post" action="app.cgi?tab=' . $tab . '">' . self::hidden($csrf, 'scan')
            . '<button class="btn pri"' . ($running ? ' disabled' : '') . '>' . ($running ? 'Scanning…' : 'Scan now') . '</button></form>';

        return self::page(Config::APP_NAME,
            '<header class="top"><a class="brand" href="app.cgi"><span class="mark">G</span><span><b>GenHost</b><small>Orphan Finder</small></span></a>' . $scan . '</header>'
            . '<nav class="tabs" aria-label="Sections">' . $nav . '</nav><main>' . $msg
            . ($view === 'settings' ? self::settings($store, $csrf, $form) : self::status($store, $groups, $running) . self::table($store, $tab, $csrf))
            . '</main><footer>' . self::h(Config::APP_NAME . ' · Version ' . Config::VERSION) . ' · Read-only: it never changes, suspends or deletes an account.</footer>',
            $running && $view !== 'settings' ? '<meta http-equiv="refresh" content="5;url=app.cgi?tab=' . $tab . '">' : '');
    }

    /** @param array<string,array<string,array<string,mixed>>> $groups */
    private static function status(Store $store, array $groups, bool $running): string
    {
        $res    = $store->read('results.json');
        $status = $store->read('status.json');
        $out    = '';
        if (!$running && $status !== [] && !$status['ok']) {
            $out .= '<div class="msg err" role="alert"><b>The last scan failed (' . self::when((int)$status['time']) . ').</b> ' . self::h((string)$status['error'])
                . ($res !== [] ? ' The list below is from the scan before it.' : '') . '</div>';
        }
        if ($res === []) {
            return $out;
        }
        $total = count($res['accounts']);
        $days  = (int)$store->state()['settings']['confirm_days'];
        $mb    = $sure = 0;
        foreach ($groups['orphan'] as $a) {
            $mb   += $a['disk_mb'] ?? 0;
            $sure += self::confirmed($a, $days) ? 1 : 0;
        }
        if ($total >= 10 && count($groups['orphan']) > $total * 0.6) {
            $out .= '<div class="msg warn"><b>' . count($groups['orphan']) . ' of ' . $total . ' accounts look like orphans, which is unusually many.</b> This server may have an IP the plugin does not know. '
                . 'Known IPs: ' . self::h(implode(', ', array_slice($res['ips'], 0, 12))) . '. Add missing ones under Settings before you act on this list.</div>';
        }
        $out .= '<div class="kpis">'
            . self::kpi('Orphan accounts', (string)count($groups['orphan']), "$sure confirmed for $days days or more")
            . self::kpi('Disk space they use', self::size((float)$mb), 'What you would get back')
            . self::kpi('Needs review', (string)count($groups['review']), 'Not counted as orphans')
            . self::kpi('Accounts checked', (string)$total, $res['checked'] . ' domains, last scan ' . self::when((int)$res['time']))
            . '</div>';
        return $out;
    }

    private static function kpi(string $label, string $value, string $foot): string
    {
        return '<div class="kpi"><div class="kl">' . self::h($label) . '</div><div class="kv">' . self::h($value) . '</div><div class="mu">' . self::h($foot) . '</div></div>';
    }

    private static function table(Store $store, string $tab, string $csrf): string
    {
        if ($store->read('results.json') === []) {
            return '<div class="card empty"><h2>No scan yet</h2><p>Click Scan now. It looks up every domain on this server in public DNS and usually takes a few minutes at most.</p></div>';
        }
        $rows = self::rows($store, $tab);
        $head = '<div class="ch"><div><h2>' . self::TABS[$tab][0] . '</h2><p class="mu">' . self::TABS[$tab][1] . '</p></div>';
        if ($rows === []) {
            return '<div class="card">' . $head . '</div><div class="empty"><p>No accounts here.</p></div></div>';
        }
        $head .= '<div class="tools"><input type="search" id="q" placeholder="Search accounts" aria-label="Search accounts"><a class="btn" href="app.cgi?view=csv&amp;tab=' . $tab . '">Download CSV</a></div></div>';
        if ($tab === 'orphan') {
            $head .= '<div class="note"><b>Before you delete an account:</b> check in WHMCS that the service is not active and paid, ask the customer, and take a backup. Then remove it through WHMCS or WHM &raquo; Terminate Accounts.</div>';
        }
        $days = (int)$store->state()['settings']['confirm_days'];
        $html = '';
        foreach ($rows as $u => $a) {
            $u    = (string)$u;
            $v    = Classifier::VERDICTS[$a['verdict']];
            $pill = '<span class="pill p-' . $v[0] . '">' . $v[1] . '</span>';
            if ($a['verdict'] === 'orphan') {
                $ok   = self::confirmed($a, $days);
                $pill = '<span class="pill ' . ($ok ? 'p-orphan' : 'p-review') . '">' . ($ok ? 'Confirmed' : 'Watching') . '</span><small>since ' . date('j M Y', (int)$a['since']) . '</small>';
            }
            $list = '';
            foreach (array_slice($a['domains'], 0, 100, true) as $d => $r) {
                $list .= '<li><b>' . self::h((string)$d) . '</b> ' . self::h($r[1]) . '</li>';
            }
            if (count($a['domains']) > 100) {
                $list .= '<li>and ' . (count($a['domains']) - 100) . ' more</li>';
            }
            $html .= '<tr><td><b>' . self::h($u) . '</b>' . ($a['suspended'] ? ' <span class="pill p-inuse">Suspended</span>' : '') . '<small>' . self::h($a['domain']) . '</small><small>Owner: ' . self::h($a['owner']) . '</small></td>'
                . '<td>' . $pill . '</td>'
                . '<td class="why"><details><summary>' . self::h($a['reason']) . ' <span class="mu">(' . count($a['domains']) . ' domain' . (count($a['domains']) === 1 ? '' : 's') . ')</span></summary><ul>' . $list . '</ul></details>'
                . ($a['note'] !== '' ? '<small>Note: ' . self::h($a['note']) . '</small>' : '') . '</td>'
                . self::num($a['disk_mb'], $a['disk_mb'] === null ? '–' : self::size((float)$a['disk_mb']))
                . self::num($a['traffic_mb'], $a['traffic_mb'] === null ? '–' : self::size((float)$a['traffic_mb']))
                . self::num($a['created'], $a['created'] ? date('j M Y', (int)$a['created']) : '–')
                . self::num($a['last_login'], $a['last_login'] ? date('j M Y', (int)$a['last_login']) : '–')
                . '<td class="r">' . self::action($u, $tab, $csrf) . '</td></tr>';
        }
        $th = '<th>Account</th><th>Status</th><th>Why</th>';
        foreach (['Disk' => 'Disk space used', 'Traffic' => 'Web, email and FTP traffic, this month and last month', 'Created' => 'Account creation date', 'Last login' => 'Last cPanel login from a new IP address. cPanel does not record repeat logins from the same IP here, so treat it as a hint.'] as $t => $tip) {
            $th .= '<th class="r" title="' . $tip . '"><button type="button" class="sort">' . $t . '</button></th>';
        }
        return '<div class="card">' . $head . '<div class="scroll"><table id="t"><thead><tr>' . $th . '<th></th></tr></thead><tbody>' . $html . '</tbody></table></div><div class="empty" id="none" hidden>No account matches your search.</div></div>';
    }

    private static function action(string $user, string $tab, string $csrf): string
    {
        if ($tab === 'inuse') {
            return '';
        }
        $open = '<form method="post" action="app.cgi?tab=' . $tab . '">';
        $id   = '<input type="hidden" name="user" value="' . self::h($user) . '">';
        if ($tab === 'kept') {
            return $open . self::hidden($csrf, 'unkeep') . $id . '<button class="btn sm">Stop keeping</button></form>';
        }
        return '<details class="keep"><summary class="btn sm">Keep</summary>' . $open . self::hidden($csrf, 'keep') . $id
            . '<input type="text" name="note" maxlength="200" placeholder="Reason (optional)" aria-label="Reason"><button class="btn sm pri">Keep account</button></form></details>';
    }

    /** @param array<string,mixed>|null $form */
    private static function settings(Store $store, string $csrf, ?array $form): string
    {
        $s    = $store->state()['settings'];
        $html = '';
        foreach (self::FIELDS as $k => [$label, $hint]) {
            $list = is_array(Store::DEFAULTS[$k]);
            $v    = $form[$k] ?? ($list ? implode("\n", $s[$k]) : (string)$s[$k]);
            $v    = self::h(is_string($v) ? $v : '');
            $html .= '<div class="field"><label for="' . $k . '">' . $label . '</label>'
                . ($list ? '<textarea id="' . $k . '" name="' . $k . '" rows="3" spellcheck="false">' . $v . '</textarea>' : '<input type="number" min="0" id="' . $k . '" name="' . $k . '" value="' . $v . '">')
                . '<p class="mu">' . self::h($hint) . ($list ? ' One per line.' : '') . '</p></div>';
        }
        return '<form class="card" method="post" action="app.cgi?view=settings">' . self::hidden($csrf, 'settings')
            . '<div class="ch"><div><h2>Settings</h2><p class="mu">A scan also runs by itself every night.</p></div></div><div class="grid">' . $html . '</div><div class="ff"><button class="btn pri">Save settings</button></div></form>';
    }

    /** @param array<string,mixed> $a */
    private static function confirmed(array $a, int $days): bool
    {
        return $a['since'] !== null && time() - (int)$a['since'] >= $days * 86400;
    }

    /** @param int|float|null $sort */
    private static function num($sort, string $text): string
    {
        return '<td class="r nw" data-v="' . ($sort ?? -1) . '">' . $text . '</td>';
    }

    private static function size(float $mb): string
    {
        return $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb, $mb < 10 && $mb > 0 ? 1 : 0) . ' MB';
    }

    private static function when(int $t): string
    {
        return date('j M Y, H:i T', $t);
    }

    private static function hidden(string $csrf, string $action): string
    {
        return '<input type="hidden" name="csrf" value="' . self::h($csrf) . '"><input type="hidden" name="action" value="' . $action . '">';
    }

    public static function message(string $title, string $text): string
    {
        return self::page($title, '<main><div class="card empty"><h2>' . self::h($title) . '</h2><p>' . self::h($text) . '</p></div></main>');
    }

    private static function page(string $title, string $body, string $head = ''): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' . $head
            . '<title>' . self::h($title) . '</title><style>' . self::CSS . '</style></head><body>' . $body . '<script>' . self::JS . '</script></body></html>';
    }

    private const CSS = <<<'CSS'
:root{--ink:#0f172a;--tx:#334155;--mu:#64748b;--bd:#e2e8f0;--bd2:#cbd5e1;--ln:#eef2f6;--sf2:#f8fafc;--brand:#c9301f;--navy:#23272e}
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;background:#f4f6fa;color:var(--tx);font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}
a{color:inherit}h2{margin:0;font-size:16px;color:var(--ink)}.mu{color:var(--mu);font-size:13px;margin:2px 0 0}.nw{white-space:nowrap}
.top{display:flex;align-items:center;justify-content:space-between;background:var(--navy);padding:0 28px;height:64px}
.brand{display:flex;align-items:center;gap:12px;text-decoration:none}.brand b{display:block;color:#fff;font-size:15px;line-height:1.25}.brand small{display:block;color:#9ca3af;font-size:12px}
.mark{width:36px;height:36px;border-radius:10px;background:var(--brand);display:grid;place-items:center;font-weight:800;font-size:18px;color:#fff}
.tabs{display:flex;gap:6px;background:#fff;border-bottom:1px solid var(--bd);padding:0 28px;overflow-x:auto}
.tabs a{padding:15px 12px 13px;color:var(--mu);text-decoration:none;font-weight:600;font-size:13.5px;border-bottom:2px solid transparent;white-space:nowrap}
.tabs a:hover,.tabs a.on{color:var(--ink)}.tabs a.on{border-color:var(--brand)}.n{background:var(--ln);border-radius:99px;padding:1px 8px;font-size:12px;margin-left:4px}
main{max-width:1360px;margin:0 auto;padding:26px 28px 8px}footer{max-width:1360px;margin:0 auto;padding:16px 28px 24px;color:var(--mu);font-size:12.5px}
.btn{display:inline-flex;align-items:center;height:38px;padding:0 16px;border-radius:8px;border:1px solid var(--bd2);background:#fff;color:var(--ink);font:inherit;font-weight:600;font-size:13.5px;cursor:pointer;text-decoration:none;white-space:nowrap}
.btn:hover{background:var(--sf2)}.btn.sm{height:30px;padding:0 11px;font-size:13px}.btn.pri{background:var(--navy);border-color:var(--navy);color:#fff}.btn.pri:hover{background:#111418}.top .btn.pri{background:var(--brand);border-color:var(--brand)}.top .btn.pri:hover{background:#ad2718}.btn:disabled{opacity:.6;cursor:default}
:focus-visible{outline:2px solid #2563eb;outline-offset:2px}
.msg{padding:13px 16px;border-radius:10px;margin-bottom:20px;border:1px solid}.msg.ok{background:#f0fdf4;border-color:#bbf7d0;color:#166534}.msg.err{background:#fef2f2;border-color:#fecaca;color:#991b1b}.msg.warn{background:#fffbeb;border-color:#fde68a;color:#92400e}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;margin-bottom:22px}.kpi,.card{background:#fff;border:1px solid var(--bd);border-radius:12px;box-shadow:0 1px 2px rgba(15,23,42,.05)}
.kpi{padding:16px 20px}.kl{color:var(--mu);font-size:13px;font-weight:600}.kv{font-size:27px;font-weight:700;color:var(--ink);margin:4px 0}
.ch{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding:16px 20px;border-bottom:1px solid var(--bd)}.tools{display:flex;gap:10px}
.note{padding:11px 20px;background:#fffbeb;border-bottom:1px solid #fde68a;color:#92400e;font-size:13.5px}
.scroll{overflow-x:auto}table{width:100%;border-collapse:collapse}th{text-align:left;font-size:12px;color:var(--mu);padding:10px 12px;background:var(--sf2);border-bottom:1px solid var(--bd);white-space:nowrap}
td{padding:12px;border-bottom:1px solid var(--ln);vertical-align:top}tbody tr:last-child td{border-bottom:0}th:first-child,td:first-child{padding-left:20px}th:last-child,td:last-child{padding-right:20px}
td b{color:var(--ink)}td small{display:block;color:var(--mu);font-size:12.5px}.r{text-align:right}.sort{border:0;background:none;padding:0;font:inherit;font-weight:700;color:inherit;cursor:pointer}.sort[data-d]:after{content:" ↓"}.sort[data-d="1"]:after{content:" ↑"}
.why{min-width:260px;max-width:430px;overflow-wrap:anywhere}.why summary{cursor:pointer}.why ul{margin:8px 0 0;padding-left:18px;font-size:13px}
.pill{display:inline-block;border-radius:99px;padding:1px 10px;font-size:12px;font-weight:600;white-space:nowrap}.p-orphan{background:#fee2e2;color:#b91c1c}.p-review{background:#fef3c7;color:#92400e}.p-inuse{background:#e2e8f0;color:#334155}
.keep summary{list-style:none}.keep summary::-webkit-details-marker{display:none}.keep form{display:flex;gap:6px;margin-top:8px;justify-content:flex-end}.keep input{width:170px;height:30px}
input,textarea{width:100%;height:38px;padding:0 12px;border:1px solid var(--bd2);border-radius:8px;font:inherit;color:var(--ink);background:#fff}textarea{height:auto;padding:8px 12px;font-family:ui-monospace,Consolas,monospace;font-size:13px}#q{width:230px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px;padding:20px}.field label{display:block;font-weight:600;color:var(--ink);margin-bottom:6px}.ff{padding:16px 20px;border-top:1px solid var(--bd);text-align:right}
.empty{text-align:center;padding:44px 24px;color:var(--mu)}.empty p{margin:6px auto 0;max-width:460px}
CSS;

    private const JS = <<<'JS'
(function(){var d=document,t=d.getElementById('t'),q=d.getElementById('q');if(!t){return;}
var b=t.tBodies[0],none=d.getElementById('none');function rows(){return Array.prototype.slice.call(b.rows);}
if(q){q.addEventListener('input',function(){var s=q.value.toLowerCase().trim(),n=0;rows().forEach(function(r){r.hidden=s!==''&&r.textContent.toLowerCase().indexOf(s)<0;if(!r.hidden){n++;}});none.hidden=n>0;});}
var s=Array.prototype.slice.call(t.querySelectorAll('.sort'));
s.forEach(function(x){x.addEventListener('click',function(){var i=x.parentNode.cellIndex,k=x.getAttribute('data-d')==='-1'?1:-1;s.forEach(function(y){y.removeAttribute('data-d');});x.setAttribute('data-d',k);
rows().sort(function(m,n){return k*(m.cells[i].getAttribute('data-v')-n.cells[i].getAttribute('data-v'));}).forEach(function(r){b.appendChild(r);});});});
})();
JS;
}
