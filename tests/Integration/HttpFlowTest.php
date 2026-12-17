<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\OAuth;
use PHPUnit\Framework\TestCase;

/** Full connector flow over HTTP, as Claude/ChatGPT do it, against `php -S` serving index.php. */
final class HttpFlowTest extends TestCase
{
    private const REDIRECT = 'http://localhost:33418/callback';

    private static LocalServer $server;
    private static string $base;
    private static string $dataDir;

    public static function setUpBeforeClass(): void
    {
        self::$dataDir = TestEnv::dataDir();
        TestEnv::install(self::$dataDir);
        self::$server = new LocalServer(self::$dataDir);
        self::$base = self::$server->base;
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        TestEnv::rmrf(self::$dataDir);
    }

    /** @return array{0: int, 1: array<string,string>, 2: string} */
    private function http(string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        return self::$server->request($method, $path, $body, $headers);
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
        $this->assertIsArray(json_decode($body, true), 'discovery answer is JSON: ' . substr($body, 0, 500));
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

        [$st] = $this->http('POST', '/oauth/authorize', ['nonce' => $nonce, 'login' => 'admin', 'password' => 'wrong', 'decision' => 'allow']);
        $this->assertSame(403, $st);
        [$st, $h] = $this->http('POST', '/oauth/authorize', ['nonce' => $nonce, 'login' => 'admin', 'password' => 'correct horse battery', 'decision' => 'allow']);
        $this->assertSame(302, $st);
        parse_str((string) parse_url($h['location'], PHP_URL_QUERY), $cb);
        $this->assertStringStartsWith(self::REDIRECT . '?', $h['location']);
        $this->assertSame('xyz', $cb['state']);

        // state is optional (PKCE protects the flow): without it, denying still redirects back to the app.
        [, , $html] = $this->http('GET', '/oauth/authorize?' . str_replace('&state=xyz', '', $query));
        preg_match('/name="nonce" value="([a-f0-9]+)"/', $html, $m);
        [$st, $h] = $this->http('POST', '/oauth/authorize', ['nonce' => $m[1], 'decision' => 'deny']);
        $this->assertSame(302, $st);
        $this->assertStringContainsString('error=access_denied', $h['location']);
        $this->assertStringNotContainsString('state=', $h['location']);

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

        // Every call lands in the activity log with the app name; list_accounts is not logged.
        [, , $body] = $this->rpc($tok['access_token'], 'tools/call', ['name' => 'list_messages', 'arguments' => ['account' => 'alice@example.test', 'unseen' => true]]);
        $this->assertArrayNotHasKey('isError', json_decode($body, true)['result']);
        $log = (new \AnyMailMcp\ActivityLog(self::$dataDir))->recent();
        $this->assertCount(2, $log);
        $this->assertSame(['list_messages', 'alice@example.test', 'INBOX · unread', null],
            [$log[0]['tool'], $log[0]['account'], $log[0]['details'], $log[0]['error']]);
        $this->assertStringContainsString('Unknown account', (string) $log[1]['error']);
        $this->assertNotSame('', $log[0]['app']);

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

    public function testLocalAppMayUseAnotherPortForEachSignIn(): void
    {
        [, , $body] = $this->http('POST', '/oauth/register', json_encode(['client_name' => 'CLI', 'redirect_uris' => ['http://127.0.0.1:5000/callback', 'https://claude.ai/cb']]),
            ['Content-Type: application/json']);
        $id = json_decode($body, true)['client_id'];
        $open = fn (string $redirect) => $this->http('GET', '/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => $id,
            'redirect_uri' => $redirect, 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']))[0];
        foreach (['http://127.0.0.1:5000/callback', 'http://127.0.0.1:61234/callback', 'http://127.0.0.1/callback', 'https://claude.ai/cb'] as $ok) {
            $this->assertSame(200, $open($ok), $ok);
        }
        foreach (['http://127.0.0.1:61234/other', 'http://localhost:5000/callback', 'https://127.0.0.1:5000/callback', 'http://127.0.0.1:5000@evil.test/callback',
            'https://claude.ai:444/cb'] as $bad) {
            $this->assertSame(400, $open($bad), $bad);
        }
    }
}
