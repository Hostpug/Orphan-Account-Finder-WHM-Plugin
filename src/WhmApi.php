<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * Reads from WHM API 1 through the whmapi1 command-line tool.
 *
 * The function list is fixed and read-only: this plugin cannot suspend,
 * change or delete an account, whatever a request asks for.
 */
final class WhmApi
{
    private const ALLOWED = ['listaccts', 'listips', 'showbw'];

    /**
     * @param array<string,string|int> $args
     * @return array<string,mixed> the "data" part of the response
     */
    public function call(string $function, array $args = []): array
    {
        if (!in_array($function, self::ALLOWED, true)) {
            throw new \InvalidArgumentException('API function not allowed.');
        }
        $cmd   = Config::whmapiCommand();
        $cmd[] = '--output=json';
        $cmd[] = $function;
        foreach ($args as $k => $v) {
            $cmd[] = $k . '=' . $v;
        }
        $null = Config::nullDevice();
        $proc = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new ScanException("Could not run whmapi1 $function.");
        }
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($proc);
        $json = json_decode($out, true);
        if (!is_array($json)) {
            throw new ScanException("whmapi1 $function returned no usable output (exit code $exit).");
        }
        if ((int)($json['metadata']['result'] ?? 0) !== 1) {
            throw new ScanException("$function failed: " . (string)($json['metadata']['reason'] ?? 'unknown error'));
        }
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }
}
