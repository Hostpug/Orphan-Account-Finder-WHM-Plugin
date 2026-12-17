<?php
declare(strict_types=1);

namespace GenHost\Orphan;

/**
 * The incoming request. The plugin runs as a CGI program under PHP CLI, so
 * there are no $_GET/$_POST: the query string and the form body are parsed here.
 */
final class Request
{
    private const MAX_BODY = 1048576;

    public string $method = 'GET';
    /** @var array<string,mixed> */
    public array $query = [];
    /** @var array<string,mixed> */
    public array $body = [];

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $body
     */
    public function __construct(string $method, array $query, array $body)
    {
        $this->method = strtoupper($method) === 'POST' ? 'POST' : 'GET';
        $this->query  = $query;
        $this->body   = $body;
    }

    public static function fromGlobals(): self
    {
        if (PHP_SAPI !== 'cli') {
            return new self((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET, $_POST);
        }
        $method = (string)(getenv('REQUEST_METHOD') ?: 'GET');
        $query  = [];
        parse_str((string)(getenv('QUERY_STRING') ?: ''), $query);
        $body = [];
        if (strtoupper($method) === 'POST') {
            $type = strtolower((string)(getenv('CONTENT_TYPE') ?: ''));
            $len  = (int)(getenv('CONTENT_LENGTH') ?: 0);
            if (strpos($type, 'application/x-www-form-urlencoded') === 0 && $len > 0 && $len <= self::MAX_BODY) {
                $raw = '';
                $in  = fopen('php://stdin', 'rb');
                while ($in && !feof($in) && strlen($raw) < $len) {
                    $chunk = fread($in, $len - strlen($raw));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $raw .= $chunk;
                }
                parse_str($raw, $body);
            }
        }
        return new self($method, $query, $body);
    }

    /** A query-string value; arrays are refused. */
    public function get(string $key, string $default = ''): string
    {
        $v = $this->query[$key] ?? $default;
        return is_string($v) ? $v : $default;
    }

    public function post(string $key, string $default = ''): string
    {
        $v = $this->body[$key] ?? $default;
        return is_string($v) ? $v : $default;
    }

    /** @return string[] */
    public function postList(string $key): array
    {
        $v = $this->body[$key] ?? [];
        if (!is_array($v)) {
            return [];
        }
        return array_values(array_filter($v, 'is_string'));
    }
}
