<?php
// A tiny DNS server on 127.0.0.1: php fake_dns.php <port> <zone.json>
// Zone: {"name|TYPE": ["value", ...]} ; "name": "servfail" | "silent" | "ok".
// Names not in the zone do not exist (NXDOMAIN).
declare(strict_types=1);
$zone = json_decode((string)file_get_contents($argv[2]), true);
$sock = stream_socket_server('udp://127.0.0.1:' . $argv[1], $no, $err, STREAM_SERVER_BIND);
$enc  = function (string $n): string {
    return implode('', array_map(function ($l) { return chr(strlen($l)) . $l; }, explode('.', $n))) . "\0";
};
while (true) {
    $p = stream_socket_recvfrom($sock, 2048, 0, $peer);
    if ($p === false || strlen($p) < 12) {
        continue;
    }
    $o = 12;
    $labels = [];
    while (($l = ord($p[$o])) > 0) {
        $labels[] = substr($p, $o + 1, $l);
        $o += $l + 1;
    }
    $name = implode('.', $labels);
    $type = unpack('n', substr($p, $o + 1, 2))[1];
    $qst  = substr($p, 12, $o + 5 - 12);
    $tn   = [1 => 'A', 2 => 'NS', 15 => 'MX', 28 => 'AAAA'][$type];
    $mode = $zone[$name] ?? '';
    if ($mode === 'silent') {
        continue;
    }
    $known = $mode === 'ok';
    foreach (['A', 'NS', 'MX', 'AAAA'] as $t) {
        $known = $known || isset($zone["$name|$t"]);
    }
    $ans = '';
    $n   = 0;
    if ($mode !== 'servfail') {
        foreach ($zone["$name|$tn"] ?? [] as $v) {
            $rt = $type;
            if (strpos($v, 'cname:') === 0) {
                $rt = 5;
                $rd = $enc(substr($v, 6));
            } elseif ($type === 1 || $type === 28) {
                $rd = inet_pton($v);
            } else {
                $rd = ($type === 15 ? pack('n', 10) : '') . ($v === '.' ? "\0" : $enc($v));
            }
            $ans .= "\xc0\x0c" . pack('n2Nn', $rt, 1, 60, strlen($rd)) . $rd;
            $n++;
        }
    }
    $rcode = $mode === 'servfail' ? 2 : ($known ? 0 : 3);
    stream_socket_sendto($sock, substr($p, 0, 2) . pack('n5', 0x8180 | $rcode, 1, $n, 0, 0) . $qst . $ans, 0, $peer);
}
