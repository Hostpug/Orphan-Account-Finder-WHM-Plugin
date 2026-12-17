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
        'login_days'   => ['Recent login period (days)', 'An account with a cPanel login this recent goes to Needs review, even when its domain is gone. 0 turns this off.'],
        'extra_ips'    => ['Extra server IPs', 'Addresses that also lead to this server but WHM does not list, such as a load balancer or a DDoS protection IP.'],
        'nameservers'  => ['Extra nameservers of ours', 'For example ns3.example.com. The ones in WHM Basic Setup are already included.'],
        'proxy_nets'   => ['Extra CDN networks', 'In the form 203.0.113.0/24. Cloudflare and Sucuri are already included.'],
        'resolvers'    => ['DNS resolvers', 'Use public resolvers. This server\'s own one may answer from old zones stored here.'],
    ];

    /** Stroke icons on a 24px grid. */
    private const ICONS = [
        'logo'     => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="M15.5 15.5 21 21M8 10.5h5"/>',
        'refresh'  => '<path d="M20 11a8 8 0 0 0-14.3-4L4 9M4 4v5h5M4 13a8 8 0 0 0 14.3 4L20 15M20 20v-5h-5"/>',
        'search'   => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
        'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        'sliders'  => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/>',
        'alert'    => '<path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.2h.01"/>',
        'ok'       => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.7 2.7L16 9.8"/>',
        'err'      => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5V13M12 16.2h.01"/>',
        'chev'     => '<path d="M9 6l6 6-6 6"/>',
        'prev'     => '<path d="M15 6l-6 6 6 6"/>',
        'bookmark' => '<path d="M6 4h12v16l-6-4.5L6 20z"/>',
        'lock'     => '<rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/>',
    ];

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function icon(string $name): string
    {
        return '<svg class="i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . self::ICONS[$name] . '</svg>';
    }

    /**
     * @param array{0:string,1:string}|null $flash
     * @param array<string,mixed>|null $form values of a refused form
     */
    public static function render(Listing $l, bool $running, string $view, string $csrf, ?array $flash, ?array $form): string
    {
        $settings = $view === 'settings';
        $here     = $settings ? 'app.cgi?view=settings' : $l->url();
        $last     = $running ? '<span class="live"><i></i>Scan in progress</span>'
            : ($l->scan === [] ? 'Not scanned yet' : 'Last scan ' . self::when((int)$l->scan['time']));

        $top = '<header class="top"><a class="brand" href="app.cgi"><span class="mark">' . self::icon('logo') . '</span><span><b>Orphan Finder</b><small>GenHost</small></span></a>'
            . '<div class="bar"><span class="last">' . $last . '</span>'
            . '<a class="btn' . ($settings ? ' on' : '') . '" href="' . ($settings ? 'app.cgi' : 'app.cgi?view=settings') . '">' . self::icon($settings ? 'prev' : 'sliders') . ($settings ? 'Back to accounts' : 'Settings') . '</a>'
            . '<form method="post" action="' . self::h($here) . '">' . self::hidden($csrf, 'scan') . '<button class="btn pri"' . ($running ? ' disabled' : '') . '>' . self::icon('refresh') . ($running ? 'Scanning' : 'Scan now') . '</button></form></div></header>';

        $msg = $flash === null ? '' : self::notice($flash[0] === 'ok' ? 'ok' : 'err', self::h($flash[1]));
        $body = $settings ? self::settings($l, $csrf, $form) : self::overview($l, $running) . self::accounts($l, $csrf);

        return self::page(Config::APP_NAME, $top . '<main' . ($running && !$settings ? ' data-reload="' . self::h($here) . '"' : '') . '>' . $msg . $body . '</main>'
            . '<footer>' . self::h(Config::APP_NAME . ' ' . Config::VERSION) . '<span>Read-only: it never changes, suspends or deletes an account.</span></footer>');
    }

    private static function notice(string $kind, string $html): string
    {
        return '<div class="msg ' . $kind . '" role="status">' . self::icon($kind === 'warn' ? 'alert' : $kind) . '<div>' . $html . '</div></div>';
    }

    private static function overview(Listing $l, bool $running): string
    {
        $out = '';
        if (!$running && $l->lastRun !== [] && !$l->lastRun['ok']) {
            $out .= self::notice('err', '<b>The last scan failed (' . self::when((int)$l->lastRun['time']) . ').</b> ' . self::h((string)$l->lastRun['error'])
                . ($l->scan !== [] ? ' The list below is from the scan before it.' : ''));
        }
        if ($l->scan === []) {
            return $out;
        }
        $n      = array_map('count', $l->groups);
        $total  = array_sum($n);
        $orphan = $l->groups['orphan'];
        $mb     = (float)array_sum(array_column($orphan, 'disk_mb'));
        $sure   = array_filter($orphan, function (array $a): bool { return $a['state'] === 'confirmed'; });
        $sureMb = (float)array_sum(array_column($sure, 'disk_mb'));
        if ($total >= 10 && $n['orphan'] > $total * 0.6) {
            $out .= self::notice('warn', '<b>' . number_format($n['orphan']) . ' of ' . number_format($total) . ' accounts look like orphans, which is unusually many.</b> This server may have an IP the plugin does not know. '
                . 'Known IPs: ' . self::h(implode(', ', array_slice($l->scan['ips'], 0, 12))) . '. Add missing ones under Settings before you act on this list.');
        }
        $bar = $legend = '';
        foreach (['orphan', 'review', 'inuse', 'kept'] as $k) {
            if ($n[$k] > 0) {
                $bar .= '<i class="c-' . $k . '" style="flex-grow:' . $n[$k] . '"></i>';
            }
            $legend .= '<li><i class="c-' . $k . '"></i>' . self::TABS[$k][0] . '<b>' . number_format($n[$k]) . '</b><span>' . self::percent($n[$k], $total) . '</span></li>';
        }
        return $out . '<section class="over"><div class="card space"><h2>Disk space used by orphans</h2><div class="big">' . self::size($mb) . '</div>'
            . '<p>' . ($n['orphan'] === 0 ? 'No orphan accounts found.' : '<b>' . self::size($sureMb) . '</b> is confirmed (' . number_format(count($sure)) . ' accounts). The rest is still being watched.') . '</p></div>'
            . '<div class="card split"><div class="sh"><h2>' . number_format($total) . ' accounts checked</h2><span>' . number_format($l->scan['checked']) . ' domains in ' . self::duration((float)$l->scan['seconds']) . '</span></div>'
            . '<div class="stackbar" aria-hidden="true">' . $bar . '</div><ul>' . $legend . '</ul></div></section>';
    }

    private static function accounts(Listing $l, string $csrf): string
    {
        if ($l->scan === []) {
            return '<section class="card empty"><span class="ei">' . self::icon('logo') . '</span><h2>No results yet</h2><p>Click Scan now to look up every domain on this server in public DNS. With thousands of accounts this can take several minutes.</p></section>';
        }
        $p   = $l->params;
        $tab = $p['tab'];
        $nav = '';
        foreach (self::TABS as $k => $t) {
            $nav .= '<a href="' . self::h($l->url(['tab' => $k, 'status' => '', 'p' => 1])) . '"' . ($k === $tab ? ' class="on" aria-current="page"' : '') . '>' . $t[0] . '<span>' . number_format($l->count($k)) . '</span></a>';
        }
        $owners = $tab === 'resellers';
        $nav   .= '<a href="' . self::h($l->url(['tab' => 'resellers', 'owner' => '', 'q' => '', 'status' => '', 'p' => 1])) . '"' . ($owners ? ' class="on" aria-current="page"' : '') . '>Resellers<span>' . number_format(count(array_diff(array_keys($l->owners()), ['root', '']))) . '</span></a>';
        $rows  = $owners ? $l->ownerRows() : $l->rows();
        $found = count($rows);
        $pages = max(1, (int)ceil($found / $p['per']));
        $page  = min($p['p'], $pages);

        $keep = '';
        foreach (['tab', 'owner', 'sort', 'dir', 'per'] as $k) {
            $keep .= '<input type="hidden" name="' . $k . '" value="' . $p[$k] . '">';
        }
        $opts = '';
        foreach ($l->statuses() as $k => $label) {
            $opts .= '<option value="' . $k . '"' . ($k === $p['status'] ? ' selected' : '') . '>' . $label . '</option>';
        }
        $filtered = $p['q'] !== '' || $p['status'] !== '';
        $tools = '<form class="tools" method="get" action="app.cgi">' . $keep
            . '<label class="search">' . self::icon('search') . '<input type="search" name="q" value="' . self::h($p['q']) . '" placeholder="' . ($owners ? 'Search reseller, domain or email' : 'Search username, domain, owner or email') . '" aria-label="Search"></label>'
            . ($p['owner'] !== '' ? '<a class="chip" href="' . self::h($l->url(['owner' => '', 'p' => 1])) . '" title="Show all resellers">Reseller: <b>' . self::h($p['owner']) . '</b><span aria-hidden="true">×</span><span class="vh">Remove this filter</span></a>' : '')
            . ($opts !== '' ? '<select name="status" data-auto aria-label="Status"><option value="">All statuses</option>' . $opts . '</select>' : '')
            . '<button class="btn">Search</button>' . ($filtered ? '<a class="clear" href="' . self::h($l->url(['q' => '', 'status' => '', 'p' => 1])) . '">Clear</a>' : '')
            . '<a class="btn csv" href="' . self::h($l->url(['p' => 1]) . '&view=csv') . '">' . self::icon('download') . 'Export CSV</a></form>';

        $out = '<section class="card"><nav class="tabs" aria-label="Account lists">' . $nav . '</nav>' . $tools . '<p class="about">' . ($owners ? 'Accounts grouped by their owner in WHM. Accounts that belong to no reseller are under root. Open a reseller to see its orphans.' : self::TABS[$tab][1])
            . ($tab === 'orphan' ? ' <b>Before you delete one:</b> check in WHMCS that it is not an active, paid service, ask the customer, and take a backup.' : '') . '</p>';
        if ($found === 0) {
            return $out . '<div class="empty"><h2>' . ($filtered ? 'No matches' : 'Nothing here') . '</h2><p>' . ($filtered ? 'Try another search, or clear the filters.' : 'No account is in this list.') . '</p></div></section>';
        }

        if ($owners) {
            $html = '';
            foreach (array_slice($rows, ($page - 1) * $p['per'], $p['per'], true) as $r) {
                $html .= self::ownerRow($r, $l);
            }
            return $out . '<div class="scroll"><table>' . self::head($l, Listing::OWNER_SORTS, ['user' => ['Reseller', ''], 'accounts' => ['Accounts', 'All accounts this reseller owns'], 'orphans' => ['Orphans', 'Orphan accounts, and their share of all its accounts'],
                'confirmed' => ['Confirmed', 'Orphans past the waiting period'], 'disk' => ['Orphan disk', 'Disk space used by its orphans'], 'total' => ['Total disk', 'Disk space used by all its accounts']]) . '<tbody>' . $html . '</tbody></table></div>'
                . self::pager($l, $found, $page, $pages) . '</section>';
        }
        $head = self::head($l, Listing::SORTS, ['user' => ['Account', ''], '' => ['Status', ''], '-' => ['Reason', ''], 'disk' => ['Disk', 'Disk space used'], 'traffic' => ['Traffic', 'Web, email and FTP, this month and last month together'],
            'created' => ['Created', 'When the account was created'], 'login' => ['Last login', 'Last cPanel login from a new IP address. Repeat logins from the same IP are not recorded, so treat it as a hint.']]);
        $html = '';
        foreach (array_slice($rows, ($page - 1) * $p['per'], $p['per'], true) as $u => $a) {
            $html .= self::row((string)$u, $a, $l, $page, $csrf);
        }
        return $out . '<div class="scroll"><table>' . $head . '<tbody>' . $html . '</tbody></table></div>'
            . self::pager($l, $found, $page, $pages) . '</section>';
    }

    /**
     * @param array<string,string> $sorts the columns that can be sorted
     * @param array<string,array{0:string,1:string}> $cols key => [label, tip]
     */
    private static function head(Listing $l, array $sorts, array $cols): string
    {
        $p  = $l->params;
        $th = '';
        foreach ($cols as $k => [$label, $tip]) {
            if (!isset($sorts[$k])) {
                $th .= '<th>' . $label . '</th>';
                continue;
            }
            $on  = $p['sort'] === $k;
            $dir = $on ? ($p['dir'] === 'desc' ? 'asc' : 'desc') : ($k === 'user' ? 'asc' : 'desc');
            $th .= '<th' . ($k === 'user' ? '' : ' class="r"') . ($on ? ' aria-sort="' . $p['dir'] . 'ending"' : '') . '><a href="' . self::h($l->url(['sort' => $k, 'dir' => $dir, 'p' => 1])) . '" title="' . $tip . '"' . ($on ? ' class="on"' : '') . '>' . $label
                . ($on ? ($p['dir'] === 'desc' ? ' ↓' : ' ↑') : '') . '</a></th>';
        }
        return '<thead><tr>' . $th . '<th><span class="vh">Action</span></th></tr></thead>';
    }

    /** @param array<string,mixed> $r */
    private static function ownerRow(array $r, Listing $l): string
    {
        $o    = (string)$r['owner'];
        $sub  = $o === 'root' ? 'Not under a reseller' : ($r['domain'] !== '' ? $r['domain'] : 'No cPanel account of its own here');
        $link = self::h($l->url(['tab' => 'orphan', 'owner' => $o, 'q' => '', 'status' => '', 'sort' => 'disk', 'dir' => 'desc', 'p' => 1]));
        $open = $o !== '' && $r['orphans'] > 0;
        return '<tr><td class="acc"><b>' . ($open ? '<a href="' . $link . '">' . self::h($o) . '</a>' : self::h($o === '' ? 'Unknown' : $o)) . '</b>' . ($r['suspended'] ? '<span class="pill p-off">Suspended</span>' : '') . '<small>' . self::h($sub) . '</small></td>'
            . '<td class="r">' . number_format($r['accounts']) . '</td>'
            . '<td class="r"><b>' . number_format($r['orphans']) . '</b><small>' . self::percent($r['orphans'], $r['accounts']) . '</small></td>'
            . '<td class="r">' . number_format($r['confirmed']) . '</td>'
            . '<td class="r"><b>' . self::size($r['orphan_mb']) . '</b></td><td class="r">' . self::size($r['total_mb']) . '</td>'
            . '<td class="r act">' . ($open ? '<a class="btn sm" href="' . $link . '">View orphans</a>' : '') . '</td></tr>';
    }

    /** @param array<string,mixed> $a */
    private static function row(string $u, array $a, Listing $l, int $page, string $csrf): string
    {
        $group = Classifier::VERDICTS[$a['verdict']][0];
        $label = ['confirmed' => 'Confirmed', 'watching' => 'Watching'][$a['state']] ?? Classifier::VERDICTS[$a['verdict']][1];
        $pill  = '<span class="pill p-' . ($a['state'] === 'watching' ? 'review' : $group) . '">' . $label . '</span>'
            . ($a['verdict'] === 'orphan' ? '<small>since ' . date('j M Y', (int)$a['since']) . '</small>' : '');
        $count = count($a['domains']);
        $list  = '';
        foreach (array_slice($a['domains'], 0, 100, true) as $d => $r) {
            $list .= '<li><b>' . self::h((string)$d) . '</b> ' . self::h($r[1]) . '</li>';
        }
        if ($count > 100) {
            $list .= '<li>and ' . ($count - 100) . ' more</li>';
        }
        $why = self::h($a['reason']);
        $why = '<details><summary>' . self::icon('chev') . '<span>' . $why . '<small>' . ($count === 1 ? '1 domain checked' : "$count domains checked") . '</small></span></summary><ul>' . $list . '</ul></details>'
            . ($a['note'] !== '' ? '<small class="keepnote">Note: ' . self::h($a['note']) . '</small>' : '');

        $tab    = $l->params['tab'];
        $action = '';
        if ($tab !== 'inuse') {
            $open = '<form method="post" action="' . self::h($l->url(['p' => $page])) . '">' . self::hidden($csrf, $tab === 'kept' ? 'unkeep' : 'keep') . '<input type="hidden" name="user" value="' . self::h($u) . '">';
            $action = $tab === 'kept' ? $open . '<button class="btn sm">Stop keeping</button></form>'
                : '<details class="keep"><summary class="btn sm">' . self::icon('bookmark') . 'Keep</summary>' . $open
                . '<label>Why keep ' . self::h($u) . '?<input type="text" name="note" maxlength="200" placeholder="Optional"></label><button class="btn sm pri">Keep account</button></form></details>';
        }
        $day = function ($t): string { return $t ? date('j M Y', (int)$t) : '<span class="na">Unknown</span>'; };
        return '<tr><td class="acc"><b>' . self::h($a['domain']) . '</b>' . ($a['suspended'] ? '<span class="pill p-off">Suspended</span>' : '')
            . '<small>' . self::h($u) . ($a['owner'] !== '' && $a['owner'] !== $u ? ' · owner ' . self::h($a['owner']) : '') . '</small></td>'
            . '<td>' . $pill . '</td><td class="why">' . $why . '</td>'
            . '<td class="r"><b>' . ($a['disk_mb'] === null ? '–' : self::size((float)$a['disk_mb'])) . '</b></td>'
            . '<td class="r">' . ($a['traffic_mb'] === null ? '–' : self::size((float)$a['traffic_mb'])) . '</td>'
            . '<td class="r">' . $day($a['created']) . '</td><td class="r">' . $day($a['last_login']) . '</td><td class="r act">' . $action . '</td></tr>';
    }

    private static function pager(Listing $l, int $found, int $page, int $pages): string
    {
        $p     = $l->params;
        $first = ($page - 1) * $p['per'] + 1;
        $per   = '';
        foreach (Listing::PER_PAGE as $n) {
            $per .= '<option' . ($n === $p['per'] ? ' selected' : '') . '>' . $n . '</option>';
        }
        $hidden = '';
        foreach (['tab', 'owner', 'q', 'status', 'sort', 'dir'] as $k) {
            $hidden .= '<input type="hidden" name="' . $k . '" value="' . self::h($p[$k]) . '">';
        }
        $link = function (int $n, string $label, string $attr = '') use ($l): string {
            return '<a href="' . self::h($l->url(['p' => $n])) . '"' . $attr . '>' . $label . '</a>';
        };
        $nav = '';
        if ($pages > 1) {
            // First, last, and the pages around the current one.
            $show = array_filter(array_unique([1, 2, $page - 1, $page, $page + 1, $pages - 1, $pages]), function (int $n) use ($pages): bool { return $n >= 1 && $n <= $pages; });
            sort($show);
            $nav  = $page > 1 ? $link($page - 1, self::icon('prev'), ' aria-label="Previous page"') : '<span class="off">' . self::icon('prev') . '</span>';
            $prev = 0;
            foreach ($show as $n) {
                $nav .= ($n > $prev + 1 ? '<span class="gap">…</span>' : '') . $link($n, number_format($n), $n === $page ? ' class="on" aria-current="page"' : '');
                $prev = $n;
            }
            $nav .= $page < $pages ? $link($page + 1, self::icon('chev'), ' aria-label="Next page"') : '<span class="off">' . self::icon('chev') . '</span>';
            $nav  = '<nav class="pages" aria-label="Pages">' . $nav . '</nav>';
        }
        return '<div class="pager"><span>Showing <b>' . number_format($first) . '–' . number_format(min($found, $first + $p['per'] - 1)) . '</b> of <b>' . number_format($found) . '</b></span>'
            . $nav . '<form method="get" action="app.cgi">' . $hidden . '<label>Rows per page <select name="per" data-auto>' . $per . '</select></label><noscript><button class="btn sm">Show</button></noscript></form></div>';
    }

    /** @param array<string,mixed>|null $form */
    private static function settings(Listing $l, string $csrf, ?array $form): string
    {
        $html = '';
        foreach (['When is an account an orphan?' => ['confirm_days', 'new_days', 'traffic_mb', 'login_days'], 'This server and DNS' => ['extra_ips', 'nameservers', 'proxy_nets', 'resolvers']] as $title => $keys) {
            $html .= '<section class="card set"><h2>' . $title . '</h2>';
            foreach ($keys as $k) {
                [$label, $hint] = self::FIELDS[$k];
                $list = is_array(Store::DEFAULTS[$k]);
                $v    = $form[$k] ?? ($list ? implode("\n", $l->settings[$k]) : (string)$l->settings[$k]);
                $v    = self::h(is_string($v) ? $v : '');
                $html .= '<div class="field"><div><label for="' . $k . '">' . $label . '</label><p>' . self::h($hint) . ($list ? ' One per line.' : '') . '</p></div>'
                    . ($list ? '<textarea id="' . $k . '" name="' . $k . '" rows="3" spellcheck="false">' . $v . '</textarea>' : '<input type="number" min="0" id="' . $k . '" name="' . $k . '" value="' . $v . '">') . '</div>';
            }
            $html .= '</section>';
        }
        return '<form class="narrow" method="post" action="app.cgi?view=settings">' . self::hidden($csrf, 'settings') . '<h1>Settings</h1><p class="lead">Changes apply from the next scan. A scan also runs by itself every night.</p>'
            . $html . '<div class="save"><button class="btn pri">Save settings</button></div></form>';
    }

    private static function size(float $mb): string
    {
        if ($mb >= 1048576) {
            return number_format($mb / 1048576, 2) . ' TB';
        }
        return $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb, $mb < 10 && $mb > 0 ? 1 : 0) . ' MB';
    }

    private static function percent(int $n, int $total): string
    {
        $p = $total > 0 ? $n * 100 / $total : 0;
        return ($p > 0 && $p < 1 ? '<1' : (string)round($p)) . '%';
    }

    private static function duration(float $s): string
    {
        return $s < 90 ? max(1, (int)round($s)) . ' sec' : round($s / 60) . ' min';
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
        return self::page($title, '<main><section class="card empty"><span class="ei">' . self::icon('lock') . '</span><h2>' . self::h($title) . '</h2><p>' . self::h($text) . '</p></section></main>');
    }

    private static function page(string $title, string $body): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . self::h($title) . '</title><style>' . self::CSS . '</style></head><body>' . $body . '<script>' . self::JS . '</script></body></html>';
    }

    private const CSS = <<<'CSS'
:root{--ink:#14181f;--tx:#414a58;--mu:#6b7482;--ln:#e6e9ee;--ln2:#d3d8e0;--bg:#f5f6f8;--soft:#f9fafb;--brand:#c9301f;--orphan:#d63a2a;--review:#e5a020;--inuse:#2f9e6e;--kept:#5b6fd6}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--tx);font:14px/1.5 Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;font-variant-numeric:tabular-nums;-webkit-font-smoothing:antialiased}
a{color:inherit}h1,h2,p,ul{margin:0}h1{font-size:22px;line-height:1.3;letter-spacing:-.015em;color:var(--ink)}h2{font-size:14px;font-weight:600;color:var(--ink)}ul{padding:0;list-style:none}
small{display:block;font-size:12.5px;color:var(--mu)}.i{width:16px;height:16px;flex:none}.vh{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
:focus-visible{outline:2px solid #3b6fe0;outline-offset:2px}
.top{display:flex;align-items:center;justify-content:space-between;gap:12px 20px;flex-wrap:wrap;background:#fff;border-bottom:1px solid var(--ln);padding:14px 28px}
.brand{display:flex;align-items:center;gap:11px;text-decoration:none}.brand b{display:block;font-size:15.5px;line-height:1.25;color:var(--ink);letter-spacing:-.01em}.brand small{line-height:1.3}
.mark{width:36px;height:36px;border-radius:9px;background:var(--brand);color:#fff;display:grid;place-items:center}.mark .i{width:20px;height:20px;stroke-width:2.2}
.bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.last{color:var(--mu);font-size:13px;margin-right:6px}
.live{display:inline-flex;align-items:center;gap:8px;color:#1d6f4c;font-weight:600}.live i{width:8px;height:8px;border-radius:50%;background:var(--inuse);animation:pulse 1.4s infinite}@keyframes pulse{50%{opacity:.25}}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;height:36px;padding:0 14px;border:1px solid var(--ln2);border-radius:8px;background:#fff;color:var(--ink);font:inherit;font-weight:600;font-size:13.5px;text-decoration:none;white-space:nowrap;cursor:pointer;transition:background .12s,border-color .12s}
.btn:hover{background:var(--soft);border-color:#b9c0cb}.btn.pri{background:var(--brand);border-color:var(--brand);color:#fff}.btn.pri:hover{background:#ae2819;border-color:#ae2819}.btn:disabled{opacity:.55;cursor:default}.btn.sm{height:30px;padding:0 10px;font-size:13px}.btn.sm .i{width:14px;height:14px}
main{max-width:1440px;margin:0 auto;padding:24px 28px 0}footer{max-width:1440px;margin:0 auto;padding:18px 28px 26px;display:flex;justify-content:space-between;gap:8px 20px;flex-wrap:wrap;color:var(--mu);font-size:12.5px}
.card{background:#fff;border:1px solid var(--ln);border-radius:12px}
.msg{display:flex;gap:10px;padding:12px 16px;border-radius:10px;margin-bottom:18px;border:1px solid;overflow-wrap:anywhere}.msg .i{width:18px;height:18px;margin-top:1px}.msg>div{min-width:0}
.msg.ok{background:#eff9f4;border-color:#c5e8d7;color:#175c3e}.msg.err{background:#fdf2f1;border-color:#f5cdc8;color:#8f2116}.msg.warn{background:#fef8ea;border-color:#f3dfae;color:#7a5107}
.over{display:grid;grid-template-columns:minmax(280px,1fr) minmax(0,2fr);gap:18px;margin-bottom:18px}.over .card{padding:20px 24px}
.big{font-size:38px;font-weight:700;line-height:1.15;letter-spacing:-.03em;color:var(--ink);margin:8px 0 6px}.space p{color:var(--mu);font-size:13px}.space p b{color:var(--ink)}
.sh{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap}.sh span{color:var(--mu);font-size:13px}
.stackbar{display:flex;gap:3px;height:12px;margin:18px 0}.stackbar i{min-width:5px;border-radius:3px}.c-orphan{background:var(--orphan)}.c-review{background:var(--review)}.c-inuse{background:var(--inuse)}.c-kept{background:var(--kept)}
.split ul{display:flex;flex-wrap:wrap;gap:8px 28px}.split li{display:flex;align-items:center;gap:7px;font-size:13px}.split li i{width:9px;height:9px;border-radius:3px}.split li b{color:var(--ink);margin-left:2px}.split li span{color:var(--mu)}
.tabs{display:flex;gap:26px;padding:0 24px;border-bottom:1px solid var(--ln);overflow-x:auto;scrollbar-width:none}.tabs a{display:flex;align-items:center;gap:8px;padding:15px 0 13px;border-bottom:2px solid transparent;color:var(--mu);font-weight:600;text-decoration:none;white-space:nowrap}
.tabs a:hover{color:var(--ink)}.tabs a.on{color:var(--ink);border-color:var(--brand)}.tabs span{background:#eef0f3;color:var(--tx);border-radius:6px;padding:0 7px;font-size:12px;line-height:20px}.tabs .on span{background:#fbe9e7;color:#a32517}
.tools{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:16px 24px 0}.csv{margin-left:auto}.clear{color:var(--mu);font-size:13px;font-weight:600}
input,textarea,select{font:inherit;color:var(--ink);background:#fff;border:1px solid var(--ln2);border-radius:8px;height:36px;padding:0 11px}input:hover,textarea:hover,select:hover{border-color:#b9c0cb}textarea{height:auto;padding:8px 11px;font:13px/1.6 ui-monospace,SFMono-Regular,Consolas,monospace;resize:vertical}::placeholder{color:#79828f;opacity:1}
.search{position:relative;flex:0 1 340px}.search .i{position:absolute;left:11px;top:10px;color:var(--mu)}.search input{width:100%;padding-left:34px}
.chip{display:inline-flex;align-items:center;gap:6px;height:36px;padding:0 12px;border-radius:8px;background:#fbe9e7;color:#a32517;font-size:13px;text-decoration:none}.chip:hover{background:#f7dad6}td.acc b a{text-decoration:none}td.acc b a:hover{text-decoration:underline}
.about{padding:12px 24px 16px;color:var(--mu);font-size:13px}.about b{color:var(--tx)}
.scroll{position:relative;overflow-x:auto;border-top:1px solid var(--ln)}table{width:100%;border-collapse:collapse}th{padding:10px 12px;text-align:left;font-size:12.5px;font-weight:600;color:var(--mu);background:var(--soft);border-bottom:1px solid var(--ln);white-space:nowrap}th a{text-decoration:none}th a:hover,th a.on{color:var(--ink)}
td{padding:13px 12px;border-bottom:1px solid #eff1f4;vertical-align:top}tbody tr:last-child td{border-bottom:0}tbody tr:hover{background:#fcfcfd}th:first-child,td:first-child{padding-left:24px}th:last-child,td:last-child{padding-right:24px}.r{text-align:right;white-space:nowrap}td b{color:var(--ink);font-weight:600}.na{color:var(--mu)}
.acc{min-width:190px;overflow-wrap:anywhere}.acc .pill{margin-left:8px}.pill{display:inline-flex;align-items:center;gap:6px;padding:0 8px;border-radius:6px;font-size:12.5px;font-weight:600;line-height:22px;white-space:nowrap}.pill+small{margin-top:3px;white-space:nowrap}
.p-orphan{background:#fdecea;color:#a32517}.p-review{background:#fdf3dc;color:#7a5107}.p-inuse{background:#e7f6ef;color:#175c3e}.p-off{background:#eceff3;color:#495364}
.why{min-width:280px;max-width:440px;overflow-wrap:anywhere}.why summary{display:flex;gap:6px;cursor:pointer;list-style:none;border-radius:4px}summary::-webkit-details-marker{display:none}.why summary .i{width:14px;height:14px;margin-top:4px;color:var(--mu);transition:transform .12s}.why [open] summary .i{transform:rotate(90deg)}
.why ul{margin:10px 0 2px 20px;padding:10px 14px;background:var(--soft);border:1px solid var(--ln);border-radius:8px;font-size:13px;max-height:260px;overflow:auto}.why li+li{margin-top:5px}.keepnote{margin:6px 0 0 20px}
.keep[open]>summary{margin-bottom:8px}.keep form{width:210px;margin-left:auto;padding:12px;text-align:left;white-space:normal;background:var(--soft);border:1px solid var(--ln);border-radius:8px}.keep label{display:block;font-size:13px;font-weight:600;color:var(--ink);overflow-wrap:anywhere}.keep input[type=text]{width:100%;height:32px;margin:6px 0 10px}
.pager{display:flex;align-items:center;justify-content:space-between;gap:12px 20px;flex-wrap:wrap;padding:14px 24px;border-top:1px solid var(--ln);font-size:13px;color:var(--mu)}.pager b{color:var(--ink)}.pager select{height:32px;padding:0 6px;margin-left:6px}
.pages{display:flex;gap:4px;flex-wrap:wrap}.pages a,.pages span{display:grid;place-items:center;min-width:32px;height:32px;padding:0 8px;border-radius:7px;font-weight:600;color:var(--tx);text-decoration:none}.pages a:hover{background:#eef0f3}.pages a.on{background:var(--ink);color:#fff}.pages .off{opacity:.35}
.empty{text-align:center;padding:56px 24px}.empty h2{font-size:16px}.empty p{max-width:440px;margin:6px auto 0;color:var(--mu)}.ei{display:inline-grid;place-items:center;width:48px;height:48px;border-radius:12px;background:#fbe9e7;color:var(--brand);margin-bottom:14px}.ei .i{width:24px;height:24px}
.narrow{max-width:920px;margin:0 auto}.lead{color:var(--mu);margin:4px 0 20px}.set{margin-bottom:18px}.set h2{padding:16px 24px;border-bottom:1px solid var(--ln);font-size:15px}.field{display:grid;grid-template-columns:minmax(0,1fr) 300px;gap:10px 32px;padding:18px 24px;border-bottom:1px solid #eff1f4}.field:last-child{border:0}.field label{font-weight:600;color:var(--ink)}.field p{color:var(--mu);font-size:13px;margin-top:2px}.field input,.field textarea{width:100%}.save{text-align:right}
@media(max-width:860px){.over,.field{grid-template-columns:minmax(0,1fr)}.top,main,footer{padding-left:16px;padding-right:16px}.csv{margin-left:0}.search{flex-basis:100%}}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
CSS;

    private const JS = <<<'JS'
(function(){var d=document;
d.querySelectorAll('select[data-auto]').forEach(function(s){s.addEventListener('change',function(){s.form.submit();});});
// The page sits in a frame as tall as itself: after a page change, go back to its top.
d.querySelectorAll('.pages a').forEach(function(a){a.addEventListener('click',function(){try{sessionStorage.setItem('gho-top','1');}catch(e){}});});
try{if(sessionStorage.getItem('gho-top')){sessionStorage.removeItem('gho-top');var t=d.querySelector('.tabs');if(t){t.scrollIntoView();}}}catch(e){}
// While a scan runs, reload now and then, but not while someone is typing or reading details.
var m=d.querySelector('main[data-reload]');if(m){setInterval(function(){var a=d.activeElement;if((a&&/^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName))||d.querySelector('details[open]')){return;}location.href=m.getAttribute('data-reload');},10000);}
})();
JS;
}
