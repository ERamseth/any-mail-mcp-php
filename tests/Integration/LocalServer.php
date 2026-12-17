<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

/** `php -S` serving index.php with its own data folder, plus a tiny HTTP client with a cookie jar. */
final class LocalServer
{
    /** @var resource */
    private $proc;
    public readonly string $base;
    /** @var array<string, string> */
    public array $cookies = [];

    public function __construct(public readonly string $dataDir)
    {
        $port = random_int(20000, 40000);
        $this->base = 'http://127.0.0.1:' . $port;
        $root = dirname(__DIR__, 2);
        $this->proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/index.php'], [
            0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes, $root, ['ANY_MAIL_MCP_DATA' => $dataDir] + getenv());
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }
    }

    public function stop(): void
    {
        proc_terminate($this->proc);
        proc_close($this->proc);
    }

    /**
     * multipart/form-data POST, like a browser form with file inputs.
     * @param array<string, string> $fields @param array<string, string> $files field name => local file path
     */
    public function upload(string $path, array $fields, array $files): array
    {
        $b = '----amm' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $k => $v) {
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
        }
        foreach ($files as $k => $file) {
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"; filename=\"" . basename($file) . "\"\r\n"
                . "Content-Type: application/octet-stream\r\n\r\n" . file_get_contents($file) . "\r\n";
        }
        return $this->request('POST', $path, $body . "--$b--\r\n", ['Content-Type: multipart/form-data; boundary=' . $b]);
    }

    /** @return array{0: int, 1: array<string,string>, 2: string} status, headers (lower-case keys), body */
    public function request(string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        $content = is_array($body) ? http_build_query($body) : $body;
        if (is_array($body)) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        if ($this->cookies !== []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(fn ($k, $v) => $k . '=' . $v, array_keys($this->cookies), $this->cookies));
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '',
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
        $res = file_get_contents($this->base . $path, false, $ctx);
        $status = 0;
        $h = [];
        $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        foreach ($lines as $line) {
            if (preg_match('~^HTTP/\S+ (\d+)~', $line, $m)) {
                $status = (int) $m[1];
            } elseif (preg_match('~^Set-Cookie:\s*([^=;]+)=([^;]*)~i', $line, $m)) {
                $h['set-cookie'] = trim(substr($line, 11));
                if ($m[2] === '' || stripos($line, 'expires=Thu, 01') !== false || preg_match('/Max-Age=0\b/i', $line)) {
                    unset($this->cookies[$m[1]]);
                } else {
                    $this->cookies[$m[1]] = $m[2];
                }
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
        }
        return [$status, $h, (string) $res];
    }
}
