<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\OAuth;
use PHPUnit\Framework\TestCase;

/** Full connector flow over HTTP, as Claude/ChatGPT do it, against `php -S` serving index.php. */
final class HttpFlowTest extends TestCase
{
    private const REDIRECT = 'http://localhost:33418/callback';

    /** @var resource|null */
    private static $server = null;
    private static string $base;
    private static string $dataDir;

    public static function setUpBeforeClass(): void
    {
        self::$dataDir = TestEnv::dataDir();
        TestEnv::install(self::$dataDir);
        $port = random_int(20000, 40000);
        self::$base = 'http://127.0.0.1:' . $port;
        $root = dirname(__DIR__, 2);
        self::$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/index.php'], [
            0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes, $root, ['ANY_MAIL_MCP_DATA' => self::$dataDir] + getenv());
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        TestEnv::rmrf(self::$dataDir);
    }

    /** @return array{0: int, 1: array<string,string>, 2: string} status, headers (lower-case), body */
    private function http(string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        $content = is_array($body) ? http_build_query($body) : $body;
        if (is_array($body)) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '',
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
        $res = file_get_contents(self::$base . $path, false, $ctx);
        $status = 0;
        $h = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('~^HTTP/\S+ (\d+)~', $line, $m)) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
        }
        return [$status, $h, (string) $res];
    }

    private function rpc(string $token, string $method, array $params = [], bool $notification = false): array
    {
        $msg = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params] + ($notification ? [] : ['id' => 1]);
        return $this->http('POST', '/mcp', json_encode($msg), ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $token]);
    }

    public function testConnectorFlow(): void
    {
        // Discovery
        [$st, , $body] = $this->http('GET', '/.well-known/oauth-protected-resource/mcp');
        $this->assertSame(200, $st);
        $this->assertSame(self::$base, json_decode($body, true)['authorization_servers'][0]);
        [, , $body] = $this->http('GET', '/.well-known/oauth-authorization-server');
        $meta = json_decode($body, true);
        $this->assertSame(['S256'], $meta['code_challenge_methods_supported']);

        // Unauthenticated MCP call -> 401 with resource metadata pointer
        [$st, $h] = $this->rpc('nope', 'tools/list');
        $this->assertSame(401, $st);
        $this->assertStringContainsString('resource_metadata="' . self::$base . '/.well-known/oauth-protected-resource"', $h['www-authenticate']);

        // Dynamic client registration: foreign redirect hosts are refused
        [$st] = $this->http('POST', '/oauth/register', json_encode(['redirect_uris' => ['https://evil.example/cb']]), ['Content-Type: application/json']);
        $this->assertSame(400, $st);
        [$st, , $body] = $this->http('POST', '/oauth/register', json_encode(['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]]), ['Content-Type: application/json']);
        $this->assertSame(201, $st);
        $clientId = json_decode($body, true)['client_id'];

        // Authorization with PKCE
        $verifier = OAuth::b64url(random_bytes(48));
        $query = http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'state' => 'xyz',
            'code_challenge' => OAuth::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'resource' => self::$base . '/mcp']);
        [$st, $h, $html] = $this->http('GET', '/oauth/authorize?' . $query);
        $this->assertSame(200, $st);
        $this->assertStringContainsString('Claude', $html);
        $this->assertStringContainsString('form-action', $h['content-security-policy']);
        preg_match('/name="nonce" value="([a-f0-9]+)"/', $html, $m);
        $nonce = $m[1];

        [$st] = $this->http('POST', '/oauth/authorize', ['nonce' => $nonce, 'password' => 'wrong', 'decision' => 'allow']);
        $this->assertSame(403, $st);
        [$st, $h] = $this->http('POST', '/oauth/authorize', ['nonce' => $nonce, 'password' => 'correct horse battery', 'decision' => 'allow']);
        $this->assertSame(302, $st);
        parse_str((string) parse_url($h['location'], PHP_URL_QUERY), $cb);
        $this->assertStringStartsWith(self::REDIRECT . '?', $h['location']);
        $this->assertSame('xyz', $cb['state']);

        // Token exchange; a code works once and only with the right verifier
        $tokenReq = ['grant_type' => 'authorization_code', 'code' => $cb['code'], 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier];
        [$st, , $body] = $this->http('POST', '/oauth/token', $tokenReq);
        $this->assertSame(200, $st, $body);
        $tok = json_decode($body, true);
        [$st] = $this->http('POST', '/oauth/token', $tokenReq);
        $this->assertSame(400, $st);

        // MCP
        [$st, , $body] = $this->rpc($tok['access_token'], 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']]);
        $this->assertSame(200, $st);
        $this->assertSame('2025-06-18', json_decode($body, true)['result']['protocolVersion']);
        [$st] = $this->rpc($tok['access_token'], 'notifications/initialized', [], true);
        $this->assertSame(202, $st);
        [, , $body] = $this->rpc($tok['access_token'], 'tools/list');
        $tools = json_decode($body, true)['result']['tools'];
        $this->assertCount(18, $tools);
        $this->assertTrue(array_column($tools, 'annotations', 'name')['read_message']['readOnlyHint']);
        [, , $body] = $this->rpc($tok['access_token'], 'tools/call', ['name' => 'list_accounts', 'arguments' => (object) []]);
        $this->assertStringContainsString('alice@example.test', json_decode($body, true)['result']['content'][0]['text']);
        [, , $body] = $this->rpc($tok['access_token'], 'tools/call', ['name' => 'read_message', 'arguments' => ['account' => 'nobody@x.ch', 'uid' => 1]]);
        $err = json_decode($body, true)['result'];
        $this->assertTrue($err['isError']);
        $this->assertStringContainsString('Unknown account', $err['content'][0]['text']);

        // Refresh tokens rotate
        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $clientId];
        [$st, , $body] = $this->http('POST', '/oauth/token', $refresh);
        $this->assertSame(200, $st);
        $this->assertNotSame($tok['access_token'], json_decode($body, true)['access_token']);
        [$st] = $this->http('POST', '/oauth/token', $refresh);
        $this->assertSame(400, $st);
    }

    public function testDataAndSourceAreNotServed(): void
    {
        // php -S ignores .htaccess, so this checks the front controller: unknown routes are 404, never file contents.
        [$st, , $body] = $this->http('GET', '/data/config.php');
        $this->assertNotSame(200, $st);
        $this->assertStringNotContainsString('admin_password_hash', $body);
    }
}
