<?php
// Test suite: php tests/run.php
// Runs a full scan against a fake whmapi1, fake /etc files and a local DNS server.
// Set GHO_DUMP_DIR=/some/dir to also save the pages.
declare(strict_types=1);

use GenHost\Orphan\App;
use GenHost\Orphan\Classifier;
use GenHost\Orphan\Csrf;
use GenHost\Orphan\DnsClient;
use GenHost\Orphan\Listing;
use GenHost\Orphan\Net;
use GenHost\Orphan\Request;
use GenHost\Orphan\ScanException;
use GenHost\Orphan\Scanner;
use GenHost\Orphan\Server;
use GenHost\Orphan\Store;
use GenHost\Orphan\WhmApi;

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/gho-test-' . bin2hex(random_bytes(4));
mkdir("$root/data", 0700, true);
mkdir("$root/etc");
putenv("GHO_DATA_DIR=$root/data");
putenv("GHO_SYSROOT=$root");
putenv("GHO_FAKE_DB=$root/whm.json");
putenv('GHO_WHMAPI_CMD=' . json_encode([PHP_BINARY, __DIR__ . '/fake_whmapi1.php']));
putenv('GHO_NO_SPAWN=1');
require __DIR__ . '/../src/bootstrap.php';

$pass = $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo $ok ? "  ok   $name\n" : "  FAIL $name  $extra\n";
}

const HERE  = '45.10.20.30';
const ELSE_ = '93.184.216.34';
$now = time();
// user => [main domain, other domains, traffic MB, age in days, expected verdict]
$cases = [
    'live'     => ['live.com', [], 500, 900, 'active'],
    'gone'     => ['gone.com', ['blog.gone.com'], 0, 900, 'orphan'],
    'expired'  => ['expired.com', ['sub.expired.com'], 0.5, 900, 'orphan'],
    'addon'    => ['oldmain.com', ['addon.com', 'addon.oldmain.com'], 0, 900, 'active'],
    'wwwonly'  => ['wwwonly.com', [], 0, 900, 'active'],
    'v6only'   => ['v6only.com', [], 0, 900, 'active'],
    'mailmx'   => ['mailmx.com', [], 0, 900, 'mail'],
    'mailhost' => ['mailhost.com', [], 0, 900, 'mail'],
    'nullmx'   => ['nullmx.com', [], 0, 900, 'orphan'],
    'dnsonly'  => ['dnsonly.com', [], 0, 900, 'dns'],
    'dnsip'    => ['dnsip.com', [], 0, 900, 'dns'],
    'ownns'    => ['ownns.com', [], 0, 900, 'dns'],
    'gluens'   => ['gluens.com', [], 0, 900, 'unknown'],
    'cfbusy'   => ['cfbusy.com', [], 300, 900, 'active'],
    'cfidle'   => ['cfidle.com', [], 0, 900, 'proxy'],
    'quic'     => ['quic.com', [], 0, 900, 'proxy'],
    'broken'   => ['broken.com', [], 0, 900, 'unknown'],
    'slow'     => ['slow.com', [], 0, 900, 'unknown'],
    'mxslow'   => ['mxslow.com', [], 0, 900, 'unknown'],
    'fresh'    => ['fresh.com', [], 0, 3, 'new'],
    'busy'     => ['busy.com', [], 50, 900, 'traffic'],
    'resell'   => ['resell.com', [], 0, 900, 'reseller'],
    'loggedin' => ['nodns.com.test', [], 0, 900, 'login'],
    'oldlogin' => ['oldlogin.test', [], 0, 900, 'orphan'],
    'nodns'    => ['nodns.com', [], 0, 900, 'orphan'],
    'wild'     => ['wildgone.com', ['*.wildgone.com'], 0, 900, 'orphan'],
    'wildlive' => ['wildlive.com', ['*.wildlive.com'], 0, 900, 'active'],
];
$accts = $bw = [];
$ud    = "*: nobody\n";
foreach ($cases as $u => $c) {
    $accts[] = ['user' => $u, 'domain' => $c[0], 'owner' => $u === 'live' ? 'resell' : 'root', 'email' => $u === 'gone' ? '=HYPERLINK("x")' : "$u@mail.test", 'plan' => 'p',
        'suspended' => $u === 'expired' ? 1 : 0, 'diskused' => $u === 'gone' ? '2048M' : '10M', 'unix_startdate' => $now - $c[3] * 86400, 'ip' => HERE, 'ipv6' => []];
    $bw[]    = ['user' => $u, 'totalbytes' => (int)($c[2] * 1048576 / 2)]; // asked twice: this month and last
    foreach (array_merge([$c[0]], $c[1]) as $d) {
        $ud .= "$d: $u\n";
    }
}
$whm = ['listaccts' => ['acct' => $accts], 'showbw' => ['acct' => $bw], 'listips' => ['ip' => [['ip' => '10.0.0.5', 'public_ip' => HERE], ['ip' => '2a01:4f8:0:0::1']]]];
file_put_contents("$root/whm.json", json_encode($whm));
file_put_contents("$root/etc/userdomains", $ud);
file_put_contents("$root/etc/wwwacct.conf", "HOST x.genhost.test\nNS ns1.genhost.test\nNS2 ns2.genhost.test\n");
mkdir("$root/home/gone", 0700, true);
touch("$root/home/gone/.lastlogin", 1700000000);
file_put_contents("$root/etc/passwd", "root:x:0:0::/root:/bin/bash\ngone:x:1001:1001::/home/gone:/bin/bash\nloggedin:x:1002:1002::/home/loggedin:/bin/bash\noldlogin:x:1003:1003::/home/oldlogin:/bin/bash\n");
foreach (['loggedin' => 89, 'oldlogin' => 90] as $u => $days) {
    mkdir("$root/home/$u", 0700, true);
    touch("$root/home/$u/.lastlogin", $now - $days * 86400);
}

$zone = [
    'live.com|A' => [HERE],
    'gone.com|A' => [ELSE_], 'gone.com|MX' => ['mx.other.test'], 'gone.com|NS' => ['ns1.other.test'], 'mx.other.test|A' => [ELSE_], 'ns1.other.test|A' => [ELSE_],
    'oldmain.com|A' => [ELSE_], 'addon.com|A' => [HERE],
    'wwwonly.com|A' => [ELSE_], 'www.wwwonly.com|A' => ['cname:edge.x.test', HERE],
    'v6only.com|A' => [ELSE_], 'v6only.com|AAAA' => ['2a01:4f8::1'],
    'mailmx.com|A' => [ELSE_], 'mailmx.com|MX' => ['mx.mailmx.com'], 'mx.mailmx.com|A' => [HERE],
    'mailhost.com|A' => [ELSE_], 'mailhost.com|MX' => ['filter.test'], 'filter.test|A' => [ELSE_], 'mail.mailhost.com|A' => [HERE],
    'nullmx.com|A' => [ELSE_], 'nullmx.com|MX' => ['.'],
    'dnsonly.com|A' => [ELSE_], 'dnsonly.com|NS' => ['ns2.genhost.test'],
    'dnsip.com|A' => [ELSE_], 'dnsip.com|NS' => ['ns1.vanity.test'], 'ns1.vanity.test|A' => [HERE],
    'ownns.com|A' => [ELSE_], 'ownns.com|NS' => ['ns1.ownns.com', 'ns2.ownns.com'], 'ns1.ownns.com|A' => [HERE], 'ns2.ownns.com|A' => [HERE],
    'gluens.com|A' => [ELSE_], 'gluens.com|NS' => ['ns1.gluens.com', 'ns2.gluens.com'],
    'cfbusy.com|A' => ['104.21.5.6'], 'cfidle.com|A' => ['172.67.1.2'],
    'quic.com|A' => ['cname:abc.quic.cloud', ELSE_],
    'broken.com' => 'servfail', 'slow.com' => 'silent',
    'mxslow.com|A' => [ELSE_], 'mxslow.com|MX' => ['mx.dead.test'], 'mx.dead.test' => 'silent',
    'fresh.com|A' => [ELSE_], 'busy.com|A' => [ELSE_], 'resell.com|A' => [ELSE_],
    'nodns.com' => 'ok', 'wildgone.com|A' => [ELSE_], '*.wildgone.com|A' => [ELSE_],
    'wildlive.com|A' => [ELSE_], '*.wildlive.com|A' => [HERE],
];
file_put_contents("$root/zone.json", json_encode($zone));
$port = random_int(20000, 40000);
$dnsP = proc_open([PHP_BINARY, __DIR__ . '/fake_dns.php', (string)$port, "$root/zone.json"], [['pipe', 'r'], ['file', "$root/dns.log", 'w'], ['file', "$root/dns.log", 'a']], $pipes);
register_shutdown_function(function () use ($dnsP): void { proc_terminate($dnsP); });
usleep(600000);

$store = new Store("$root/data");
$dns   = new DnsClient(["127.0.0.1:$port"], 0.4);
$scan  = function (int $t) use ($store, $dns): array {
    (new Scanner($store, new Server(new WhmApi()), $dns))->run($t);
    return $store->read('results.json')['accounts'];
};

echo "Verdicts\n";
$r = $scan($now);
foreach ($cases as $u => $c) {
    check("$u is {$c[4]}", $r[$u]['verdict'] === $c[4], $r[$u]['verdict'] . ': ' . $r[$u]['reason']);
}
check('traffic adds this month and last', $r['cfbusy']['traffic_mb'] == 300);
check('last login date read', $r['gone']['last_login'] === 1700000000 && $r['live']['last_login'] === null);
check('disk size parsed', $r['gone']['disk_mb'] == 2048 && Server::mb('1.5G') === 1536.0 && Server::mb('unlimited') === null);

echo "Orphan age\n";
$r = $scan($now + 5 * 86400);
check('date is kept between scans', $r['gone']['since'] === $now);
$brk = $zone;
$w   = $whm;
$w['listaccts']['acct'][1]['unix_startdate'] = $now;
file_put_contents("$root/whm.json", json_encode($w));
$r = $scan($now + 40 * 86400);
check('date restarts when the username is reused', $r['gone']['verdict'] === 'orphan' && $r['gone']['since'] === $now + 40 * 86400);
file_put_contents("$root/whm.json", json_encode($whm));

echo "Failing safely\n";
$fails = function (callable $fn): string {
    try {
        $fn();
    } catch (ScanException $e) {
        return $e->getMessage();
    }
    return '';
};
$before = file_get_contents("$root/data/results.json");
$dead   = new DnsClient(['127.0.0.1:' . ($port + 1)], 0.05);
check('no DNS answers: the scan fails', strpos($fails(function () use ($store, $dead) { (new Scanner($store, new Server(new WhmApi()), $dead))->run(); }), 'UDP port 53') !== false);
check('and the old results stay', file_get_contents("$root/data/results.json") === $before && $store->read('status.json')['ok'] === false);
rename("$root/etc/userdomains", "$root/etc/ud");
check('no userdomains file: the scan fails', $fails(function () use ($scan, $now) { $scan($now); }) !== '');
rename("$root/etc/ud", "$root/etc/userdomains");
$w = $whm;
unset($w['showbw']);
file_put_contents("$root/whm.json", json_encode($w));
check('no traffic figures: nothing is called an orphan', !in_array('orphan', array_column($scan($now), 'verdict'), true));
file_put_contents("$root/whm.json", json_encode($whm));
$lock = $store->scanLock();
check('a second scan does not start', (new Scanner($store, new Server(new WhmApi()), $dns))->run() === false);
fclose($lock);
$refused = false;
try {
    (new WhmApi())->call('removeacct', ['username' => 'gone']);
} catch (\InvalidArgumentException $e) {
    $refused = true;
}
check('account changes are impossible', $refused);

echo "DNS packets\n";
$q = DnsClient::packet(7, 'a.test', 1);
check('a question is not an answer', DnsClient::parse($q, 'a.test', 1) === null);
$hdr = substr(DnsClient::packet(7, 'a.test', 1), 12, 12);
check('answer to another name is ignored', DnsClient::parse(pack('n6', 7, 0x8180, 1, 0, 0, 0) . $hdr, 'b.test', 1) === null);
check('cut-short answer is a failure', DnsClient::parse(pack('n6', 7, 0x8180, 1, 1, 0, 0) . $hdr, 'a.test', 1)['status'] === 'servfail');
check('pointer loop does not hang', DnsClient::parse(pack('n6', 7, 0x8180, 1, 1, 0, 0) . $hdr . "\xc0\x18", 'a.test', 1)['status'] === 'servfail');
$ok = true;
for ($i = 0; $i < 3000; $i++) {
    DnsClient::parse(pack('n6', 7, 0x8180, 1, random_int(0, 3), 0, 0) . $hdr . random_bytes(random_int(1, 60)), 'a.test', 1);
}
check('random bytes never crash it', $ok);
check('CIDR matching', Net::inAny('104.31.255.255', ['104.24.0.0/13']) && !Net::inAny('104.32.0.0', ['104.24.0.0/13']) && Net::inAny('2606:4700::1', ['2606:4700::/32']) && !Net::inAny('1.2.3.4', ['2606:4700::/32']));

echo "Pages\n";
$scan($now - 10 * 86400);
$scan($now);
$csrf = (new Csrf(Csrf::loadSecret("$root/data"), 'root', 'sess'))->token();
$get  = function (array $q) { return App::handle(new Request('GET', $q, []), 'root', 'sess'); };
$post = function (array $b) use ($csrf) { return App::handle(new Request('POST', [], $b + ['csrf' => $csrf]), 'root', 'sess'); };
$page = $get([]);
check('orphan list', strpos($page, '<b>gone.com</b>') !== false && strpos($page, '<b>live.com</b>') === false && strpos($page, 'Confirmed') !== false);
check('resellers and guests are refused', strpos(App::handle(new Request('GET', [], []), 'resell', 's'), 'Only the root user') !== false && strpos(App::handle(new Request('GET', [], []), '', ''), 'Only the root user') !== false);
check('a form without a token is refused', strpos(App::handle(new Request('POST', [], ['action' => 'keep', 'user' => 'gone']), 'root', 'sess'), 'expired') !== false && $store->state()['keep'] === []);
$page = $post(['action' => 'keep', 'user' => 'gone', 'note' => '<script>x</script>']);
check('keep moves it off the list', strpos($page, 'value="gone"') === false && isset($store->state()['keep']['gone']));
$kept = $get(['tab' => 'kept']);
check('note is escaped', strpos($kept, '&lt;script&gt;x') !== false && strpos($kept, '<script>x') === false);
check('unknown account cannot be kept', strpos($post(['action' => 'keep', 'user' => 'nope']), 'not in the last scan') !== false);
$post(['action' => 'unkeep', 'user' => 'gone']);
check('unkeep brings it back', strpos($get([]), 'value="gone"') !== false);
$csv = App::csv(new Listing($store));
check('CSV', strpos($csv, "gone,gone.com,\"Orphan (") !== false && strpos($csv, "'=HYPERLINK") !== false && strpos($csv, 'live.com') === false);
$good = ['action' => 'settings', 'confirm_days' => '14', 'new_days' => '30', 'traffic_mb' => '10', 'login_days' => '60', 'extra_ips' => "45.1.1.1\n45.1.1.2", 'nameservers' => 'NS9.genhost.in', 'proxy_nets' => '45.9.0.0/24', 'resolvers' => '1.1.1.1 9.9.9.9'];
$post($good);
$s = $store->state()['settings'];
check('settings saved', $s['confirm_days'] === 14 && $s['login_days'] === 60 && $s['extra_ips'] === ['45.1.1.1', '45.1.1.2'] && $s['nameservers'] === ['ns9.genhost.in']);
foreach (['confirm_days' => '-1', 'login_days' => 'x', 'extra_ips' => '1.2.3', 'resolvers' => '', 'proxy_nets' => '1.2.3.4/99', 'nameservers' => 'a b;c'] as $k => $bad) {
    $post([$k => $bad] + $good);
    check("bad $k refused", $store->state()['settings'] === $s);
}
check('every verdict has a tab', array_diff(array_column(array_values(Classifier::VERDICTS), 0), array_keys(\GenHost\Orphan\View::TABS)) === []);

echo "Large server\n";
$big = $store->read('results.json');
$tpl = $big['accounts'];
$big['accounts'] = [];
for ($i = 1; $i <= 4200; $i++) {
    $v = ['orphan', 'live', 'cfidle', 'live', 'live', 'live', 'mailmx', 'live', 'busy', 'live'][$i % 10];
    $a = $tpl[$v === 'orphan' ? 'gone' : $v];
    $a['domain']  = sprintf('site%04d.com', $i);
    $a['domains'] = [$a['domain'] => array_values($a['domains'])[0], "blog$i.net" => ['elsewhere', 'points to 93.184.216.34']];
    $a['reason']  = $a['domain'] . ' ' . array_values($a['domains'])[0][1];
    $a['disk_mb'] = $i === 10 ? null : ($i * 37) % 9000;
    $a['email']   = 'x@mail.test';
    $a['since']   = $a['verdict'] === 'orphan' ? $now - ($i % 20) * 86400 : null;
    if ($a['verdict'] === 'orphan' && $i % 20 === 0) {
        $a['since'] = $now - 20 * 86400;
    }
    $a['owner']   = $i % 10 === 0 && $i <= 1000 ? 'resa' : ($i % 3 === 0 ? 'resb' : 'root');
    $big['accounts'][sprintf('user%04d', $i)] = $a;
}
$big['checked'] = 8400;
$big['seconds'] = 412;
$store->write('results.json', $big);
$t    = microtime(true);
$html = $get(['tab' => 'inuse']);
check('a page of 4200 accounts is quick and small', microtime(true) - $t < 1.5 && strlen($html) < 200000, round(microtime(true) - $t, 2) . 's ' . strlen($html));
$seen = [];
for ($i = 1; $i <= 59; $i++) {
    preg_match_all('/<td class="acc"><b>([^<]+)/', $get(['tab' => 'inuse', 'p' => (string)$i]), $m);
    $seen = array_merge($seen, $m[1]);
}
check('the pages together show every account once', count($seen) === 2940 && count(array_unique($seen)) === 2940, (string)count($seen));
$rows = function (array $q) use ($store): array { return (new Listing($store, $q))->rows(); };
check('search covers all pages and addon domains', array_keys($rows(['tab' => 'inuse', 'q' => 'BLOG4101.net'])) === ['user4101']);
check('status filter', count($rows(['status' => 'confirmed'])) === 210 && count($rows(['status' => 'watching'])) === 210 && count($rows(['tab' => 'review', 'status' => 'proxy'])) === 420);
$asc = array_column($rows(['sort' => 'disk', 'dir' => 'asc']), 'disk_mb');
check('sorting, unknown sizes last', $asc[0] <= $asc[1] && end($asc) === null);
check('a page number that is too high shows the last page', strpos($get(['p' => '999']), '401–420') !== false);
check('bad values fall back', (new Listing($store, ['tab' => 'x', 'sort' => 'y', 'per' => '9999', 'p' => '-4', 'q' => ['a'], 'status' => '"><b>']))->params === (new Listing($store))->params);
check('search text is escaped', strpos($get(['q' => '"><script>z']), '<script>z') === false);
check('CSV has every match, not one page', substr_count(App::csv(new Listing($store, ['p' => '2'])), "\n") === 421);

echo "Resellers\n";
$o   = (new Listing($store))->owners();
$a   = (new Listing($store, ['owner' => 'resa']))->rows();
$all = (new Listing($store))->groups;
check('totals per reseller', $o['resa']['accounts'] === 100 && $o['resa']['orphans'] === 100 && $o['resa']['confirmed'] === 50 && abs($o['resa']['orphan_mb'] - array_sum(array_column($a, 'disk_mb'))) < 0.01);
check('the totals add up to the whole server', array_sum(array_column($o, 'accounts')) === 4200 && array_sum(array_column($o, 'orphans')) === 420 && abs(array_sum(array_column($o, 'orphan_mb')) - array_sum(array_column($all['orphan'], 'disk_mb'))) < 0.01);
check('owner filter is exact', count($a) === 100 && array_unique(array_column($a, 'owner')) === ['resa'] && count($rows(['owner' => 'res'])) === 0);
$html = $get(['tab' => 'resellers']);
check('reseller page links to its orphans', strpos($html, 'app.cgi?tab=orphan&amp;owner=resa"') !== false && strpos($html, 'Not under a reseller') !== false);
check('tab counts follow the reseller', strpos($get(['owner' => 'resa']), 'In use<span>0</span>') !== false);
check('search and sort resellers', array_column((new Listing($store, ['tab' => 'resellers', 'q' => 'RESB']))->ownerRows(), 'owner') === ['resb'] && array_column((new Listing($store, ['tab' => 'resellers', 'sort' => 'user', 'dir' => 'asc']))->ownerRows(), 'owner') === ['resa', 'resb', 'root']);
check('bad owner value is dropped', (new Listing($store, ['owner' => "a\"\r\nX: y"]))->params['owner'] === '');
$csv = App::csv(new Listing($store, ['tab' => 'resellers']));
check('reseller CSV', substr_count($csv, "\n") === 4 && strpos($csv, "resa,,,100,100,50,") !== false);
check('CSV of one reseller', substr_count(App::csv(new Listing($store, ['owner' => 'resa'])), "\n") === 101);

$dump = getenv('GHO_DUMP_DIR');
if (is_string($dump) && $dump !== '') {
    foreach (['orphan', 'review', 'inuse'] as $t) {
        file_put_contents("$dump/$t.html", $get(['tab' => $t] + ($t === 'inuse' ? ['p' => '7'] : [])));
    }
    file_put_contents("$dump/resellers.html", $get(['tab' => 'resellers']));
    file_put_contents("$dump/owner.html", $get(['owner' => 'resa']));
    file_put_contents("$dump/settings.html", $get(['view' => 'settings']));
}
$log = @file_get_contents("$root/data/error.log");
check('no PHP warnings', strpos((string)$log, 'PHP ') === false, (string)$log);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
