<?php
declare(strict_types=1);

namespace AnyMailMcp;

use AnyMailMcp\Mail\Signature;
use Throwable;

/** HTTP front controller: routes OAuth, discovery, signature assets and MCP requests. */
final class App
{
    public static function run(string $appDir): never
    {
        try {
            $cfg = Config::load($appDir);
        } catch (Throwable $e) {
            error_log('any-mail-mcp: config: ' . $e->getMessage());
            Http::json(['error' => 'server_misconfigured', 'error_description' => 'Configuration cannot be loaded'], 500);
        }
        Http::securityHeaders($cfg);
        $route = Http::route();
        $base = Http::baseUrl($cfg);
        $oauth = OAuth::forConfig($cfg);
        (new Users($cfg))->migrateLegacy();

        if (str_starts_with($route, '/signature-assets/')) {
            self::asset($cfg, substr($route, strlen('/signature-assets/')));
        }
        if (Http::method() === 'OPTIONS') {
            self::cors();
            http_response_code(204);
            exit;
        }
        if (!Http::isHttps($cfg) && !Http::isLocal()) {
            Http::json(['error' => 'https_required', 'error_description' => 'Serve this app over HTTPS'], 403);
        }

        // RFC 8414 / RFC 9728 discovery, also with the resource path appended (".../mcp").
        if (preg_match('~^/\.well-known/(oauth-authorization-server|openid-configuration)(/.*)?$~', $route)) {
            self::cors();
            Http::json($oauth->authorizationServerMetadata($base));
        }
        if (preg_match('~^/\.well-known/oauth-protected-resource(/.*)?$~', $route)) {
            self::cors();
            Http::json($oauth->protectedResourceMetadata($base));
        }

        if ($route === '/setup' || $route === '/help' || $route === '/invite' || $route === '/admin' || str_starts_with($route, '/admin/')) {
            Admin\Admin::handle($cfg, $oauth, $base, $route);
        }
        match ($route) {
            '/oauth/register' => (function () use ($oauth, $base) { self::cors(); $oauth->register($base); })(),
            '/oauth/authorize' => $oauth->authorize($base),
            '/oauth/token' => (function () use ($oauth, $base) { self::cors(); $oauth->token($base); })(),
            '/', '/mcp' => self::mcp($cfg, $oauth, $base),
            default => Http::json(['error' => 'not_found'], 404),
        };
        exit;
    }

    private static function mcp(Config $cfg, OAuth $oauth, string $base): never
    {
        self::cors();
        $method = Http::method();
        if ($method === 'GET' && !str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/event-stream')) {
            if (!$cfg->isInstalled()) {
                Http::redirect($base . '/setup');
            }
            Http::html(Page::render('any-mail-mcp is running', View::render('running', ['base' => $base])));
        }
        if ($method !== 'POST') {
            header('Allow: POST');
            Http::json(['error' => 'method_not_allowed'], 405);
        }
        $who = $oauth->authenticate(Http::bearerToken());
        if ($who === null) {
            Http::json(['error' => 'invalid_token', 'error_description' => 'Authorization required'], 401, [$oauth->challengeHeader($base)]);
        }
        $raw = file_get_contents('php://input', false, null, 0, 40_000_000);
        try {
            $payload = json_decode((string) $raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            Http::json(McpServer::error(null, -32700, 'Parse error'), 400);
        }
        @set_time_limit(120);
        $crypto = new Crypto($cfg->dataDir);
        $user = (new Users($cfg))->get($who['user']);
        $log = new ActivityLog($cfg->dataDir);
        $response = (new McpServer(Tools::create($cfg, $crypto, $base, $user, ['id' => $who['user'], 'name' => $user['name'] ?? null, 'app' => $who['app']]), $log, $who['app'], $who['user'], $user['name'] ?? null))->handle($payload);
        if ($response === null) {
            http_response_code(202);
            exit;
        }
        Http::json($response);
    }

    /** Signature logos are public by design (mail clients load them without credentials). */
    private static function asset(Config $cfg, string $file): never
    {
        $sig = new Signature($cfg->dataDir . '/signature-assets', '');
        $path = $sig->assetPath(rawurldecode($file));
        if ($path === null) {
            Http::json(['error' => 'not_found'], 404);
        }
        $type = Mail\Mime::guessMime($path);
        header_remove('Cache-Control');
        header('Content-Type: ' . $type);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Length: ' . filesize($path));
        if ($type === 'image/svg+xml') {
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
        }
        readfile($path);
        exit;
    }

    private static function cors(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Protocol-Version, Mcp-Session-Id');
        header('Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id');
    }
}
