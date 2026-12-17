<?php
declare(strict_types=1);

namespace AnyMailMcp;

/** Request/response helpers for the front controller. */
final class Http
{
    public static function isHttps(Config $cfg): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443' || ($_SERVER['REQUEST_SCHEME'] ?? '') === 'https') {
            return true;
        }
        return $cfg->get('trust_proxy') === true
            && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /** True for local development (php -S on localhost), where plain HTTP is accepted. */
    public static function isLocal(): bool
    {
        $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '');
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    public static function host(Config $cfg): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        if ($cfg->get('trust_proxy') === true && !empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
            $host = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_HOST'])[0]);
        }
        return preg_replace('/[^A-Za-z0-9.:\[\]-]/', '', $host) ?: 'localhost';
    }

    /** Path of the app folder below the web root, '' when installed at the root. */
    public static function basePath(): string
    {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        // Only the front controller tells where the app lives. (php -S up to 8.3 reports paths with a dot,
        // like /.well-known/…, as the script name itself.)
        if (basename($script) !== 'index.php') {
            return '';
        }
        $dir = dirname($script);
        $dir = rtrim($dir, '/.');
        return $dir === '' ? '' : '/' . ltrim($dir, '/');
    }

    /**
     * Public base URL without trailing slash, e.g. https://mail.example.com. Pinned in the config (public_url)
     * once an admin signs in, so links and OAuth metadata never depend on the Host header of a request.
     */
    public static function baseUrl(Config $cfg): string
    {
        $fixed = $cfg->get('public_url');
        if (is_string($fixed) && $fixed !== '') {
            return rtrim($fixed, '/');
        }
        return self::detectedBaseUrl($cfg);
    }

    /** Base URL as seen in the current request. */
    public static function detectedBaseUrl(Config $cfg): string
    {
        $scheme = self::isHttps($cfg) ? 'https' : 'http';
        return $scheme . '://' . self::host($cfg) . self::basePath();
    }

    /** Route below the base path, e.g. "/oauth/token"; "?r=/oauth/token" works without URL rewriting. */
    public static function route(): string
    {
        if (isset($_GET['r']) && is_string($_GET['r'])) {
            return '/' . ltrim($_GET['r'], '/');
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = self::basePath();
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $path = '/' . ltrim($path, '/');
        return $path === '/index.php' ? '/' : $path;
    }

    /** The request body decoded as a JSON object (read up to $max bytes), or null if it is not one. */
    public static function jsonBody(int $max = 65536): ?array
    {
        $v = json_decode((string) file_get_contents('php://input', false, null, 0, $max), true);
        return is_array($v) ? $v : null;
    }

    public static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    public static function bearerToken(): ?string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($h === null && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                if (strcasecmp((string) $k, 'Authorization') === 0) {
                    $h = $v;
                }
            }
        }
        return is_string($h) && preg_match('/^Bearer\s+(\S+)$/i', $h, $m) ? $m[1] : null;
    }

    public static function clientIp(Config $cfg): string
    {
        if ($cfg->get('trust_proxy') === true && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            // The proxy appends the address it saw; everything left of it was sent by the client and can be made up.
            $hops = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim((string) end($hops));
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public static function securityHeaders(Config $cfg): void
    {
        if (self::isHttps($cfg) && !self::isLocal()) {
            header('Strict-Transport-Security: max-age=31536000'); // browsers then never try plain HTTP for this site
        }
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
    }

    /** Sets an HTTP-only, same-site cookie for this installation's path ($expires 0 = until the browser closes). */
    public static function setCookie(Config $cfg, string $name, string $value, int $expires = 0): void
    {
        setcookie($name, $value, [
            'expires' => $expires,
            'path' => self::basePath() . '/',
            'secure' => self::isHttps($cfg),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($headers as $h) {
            header($h);
        }
        echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** @param string[] $formTargets extra form-action sources (browsers apply form-action to the redirect after POST) */
    public static function html(string $html, int $status = 200, array $formTargets = []): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $targets = implode(' ', array_map(fn ($t) => preg_replace('/[^A-Za-z0-9:\/.\[\]-]/', '', $t), $formTargets));
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self' $targets; frame-ancestors 'none'; base-uri 'none'");
        echo $html;
        exit;
    }

    public static function redirect(string $url): never
    {
        http_response_code(302);
        header('Location: ' . $url);
        exit;
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
