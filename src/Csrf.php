<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * Form tokens. WHM's /cpsess…/ URL token already blocks cross-site
 * requests; this adds a second check bound to the user and their WHM session.
 * A token is valid for the day it was made and the next day.
 */
final class Csrf
{
    private string $secret;
    private string $user;
    private string $session;

    public function __construct(string $secret, string $user, string $session)
    {
        $this->secret  = $secret;
        $this->user    = $user;
        $this->session = $session;
    }

    public static function loadSecret(string $dir): string
    {
        $file = $dir . '/secret';
        if (!is_file($file)) {
            $old = umask(077);
            file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
            umask($old);
        }
        @chmod($file, 0600);
        $s = trim((string)file_get_contents($file));
        if (strlen($s) < 32) {
            throw new \RuntimeException('The secret file is too short.');
        }
        return $s;
    }

    public function token(?int $day = null): string
    {
        $day = $day ?? (int)floor(time() / 86400);
        return hash_hmac('sha256', $this->user . '|' . $this->session . '|' . $day, $this->secret);
    }

    public function verify(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $today = (int)floor(time() / 86400);
        return hash_equals($this->token($today), $token) || hash_equals($this->token($today - 1), $token);
    }
}
