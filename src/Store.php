<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * Root-only JSON files.
 *   state.json    settings and the "keep" list (written by the page)
 *   results.json  the last good scan           (written by the scanner)
 *   status.json   how the last scan went       (written by the scanner)
 */
final class Store
{
    public const DEFAULTS = [
        'confirm_days' => 7,
        'new_days'     => 30,
        'traffic_mb'   => 10,
        'login_days'   => 90,
        'extra_ips'    => [],
        'nameservers'  => [],
        'proxy_nets'   => [],
        'resolvers'    => ['1.1.1.1', '8.8.8.8'],
    ];

    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = $dir;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new \RuntimeException("Could not create $dir.");
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @return array{settings:array<string,mixed>,keep:array<string,array<string,mixed>>} */
    public function state(): array
    {
        $s = $this->read('state.json');
        return [
            'settings' => array_merge(self::DEFAULTS, array_intersect_key((array)($s['settings'] ?? []), self::DEFAULTS)),
            'keep'     => (array)($s['keep'] ?? []),
        ];
    }

    /** Changes state.json under a lock. $fn gets the state and returns the new one. */
    public function update(callable $fn): void
    {
        $lock = fopen($this->dir . '/state.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the state file.');
        }
        $this->write('state.json', $fn($this->state()));
        fclose($lock);
    }

    /** @return array<string,mixed> [] when the file does not exist yet */
    public function read(string $file): array
    {
        $path = $this->dir . '/' . $file;
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            throw new \RuntimeException("$path is damaged.");
        }
        return $data;
    }

    /** @param array<string,mixed> $data */
    public function write(string $file, array $data): void
    {
        $path = $this->dir . '/' . $file;
        $tmp  = $path . '.' . bin2hex(random_bytes(4));
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $old  = umask(077);
        $ok   = file_put_contents($tmp, $json) === strlen($json) && rename($tmp, $path);
        umask($old);
        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException("Could not write $path.");
        }
    }

    /** @return resource|null the lock, or null when a scan is already running */
    public function scanLock()
    {
        $h = fopen($this->dir . '/scan.lock', 'c');
        if ($h === false) {
            throw new \RuntimeException('Could not open the scan lock.');
        }
        return flock($h, LOCK_EX | LOCK_NB) ? $h : null;
    }

    public function scanRunning(): bool
    {
        $h = $this->scanLock();
        if ($h === null) {
            return true;
        }
        fclose($h);
        return false;
    }
}
