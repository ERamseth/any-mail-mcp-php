<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\Mail\MailService;
use AnyMailMcp\OAuth;
use AnyMailMcp\Users;
use PHPUnit\Framework\TestCase;

/**
 * Several people on one installation: an older single-password install becomes an admin account,
 * the admin invites a colleague with one mailbox, and Claude only ever sees that person's mailboxes.
 */
final class TeamFlowTest extends TestCase
{
    private const REDIRECT = 'http://localhost:33418/callback';
    private const BEN_PASSWORD = 'bens own long password';

    private LocalServer $server;
    private string $dataDir;

    protected function setUp(): void
    {
        TestEnv::skipUnlessAvailable($this);
        $this->dataDir = TestEnv::dataDir();
        TestEnv::install($this->dataDir); // legacy: admin_password_hash, mailboxes alice@ and bob@
        $this->server = new LocalServer($this->dataDir);
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop();
            TestEnv::rmrf($this->dataDir);
        }
    }

    private function http(string $method, string $path, ?array $form = null): array
    {
        return $this->server->request($method, $path, $form);
    }

    private static function csrf(string $html): string
    {
        preg_match('~name="csrf" value="([a-f0-9]+)"~', $html, $m);
        return $m[1] ?? '';
    }

    public function testTeam(): void
    {
        // The old admin password still works, now as login "admin" with access to every mailbox.
        $this->assertSame(302, $this->http('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery'])[0]);
        [, , $html] = $this->http('GET', '/admin/users');
        $this->assertStringContainsString('2 mailboxes', $html);
        $csrf = self::csrf($html);

        // Invite Ben with access to bob@ only.
        [$st, , $html] = $this->http('POST', '/admin/users', ['csrf' => $csrf, 'action' => 'create', 'name' => 'Ben',
            'login' => 'Ben@Example.test', 'role' => 'user', 'mailboxes' => ['bob@example.test' => '1']]);
        $this->assertSame(200, $st);
        $this->assertSame(1, preg_match('~/invite\?t=([a-f0-9]{48})~', $html, $m), 'invitation link shown');
        $invite = '/invite?t=' . $m[1];
        $this->assertSame(400, $this->http('POST', '/admin/users', ['csrf' => $csrf, 'action' => 'create', 'name' => 'Ben again',
            'login' => 'ben@example.test', 'role' => 'user'])[0], 'logins are unique');

        // Ben opens the link, sets a password and is signed in as a normal user.
        $this->server->cookies = [];
        [$st, , $html] = $this->http('GET', $invite);
        $this->assertSame(200, $st);
        $this->assertStringContainsString('bob@example.test', $html);
        $this->assertStringNotContainsString('alice@example.test', $html);
        $this->assertSame(302, $this->http('POST', $invite, ['password' => self::BEN_PASSWORD, 'password2' => self::BEN_PASSWORD])[0]);
        $this->assertSame(410, $this->http('GET', $invite)[0], 'links work once');
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('Your mailboxes', $html);
        $this->assertStringContainsString('bob@example.test', $html);
        $this->assertStringNotContainsString('alice@example.test', $html);
        $this->assertSame(403, $this->http('GET', '/admin/users')[0]);
        $this->assertSame(403, $this->http('GET', '/admin/account?email=bob%40example.test')[0]);
        $this->assertSame(404, $this->http('GET', '/admin/signature?email=alice%40example.test')[0]);

        // Personal signature for the shared mailbox.
        [, , $html] = $this->http('GET', '/admin/signature?email=bob%40example.test');
        $this->assertStringNotContainsString('name="logo"', $html, 'only admins edit the mailbox signature');
        $this->http('POST', '/admin/signature?email=bob%40example.test', ['csrf' => self::csrf($html), 'action' => 'personal', 'text' => "Ben\nSupport team"]);

        // Ben connects Claude with his own login: only bob@ is visible, and his signature is used.
        $token = $this->connect('ben@example.test', self::BEN_PASSWORD);
        $accounts = $this->tool($token, 'list_accounts', []);
        $this->assertStringContainsString('bob@example.test', $accounts);
        $this->assertStringNotContainsString('alice@example.test', $accounts);
        $this->assertStringContainsString('Unknown account', $this->tool($token, 'list_messages', ['account' => 'alice@example.test']));

        putenv('ANY_MAIL_MCP_DATA=' . $this->dataDir);
        $cfg = Config::load(dirname(__DIR__, 2));
        $users = new Users($cfg);
        $ben = $users->get($users->idByLogin('ben@example.test'));
        $this->assertSame("Ben\nSupport team", (new MailService($cfg, new Crypto($this->dataDir), $ben))->account('bob@example.test')['signature']['text']);

        // A hidden-instruction scenario: Claude tries to mail a stranger. The server holds it until Ben approves.
        $held = json_decode($this->tool($token, 'send_message', ['account' => 'bob@example.test', 'to' => 'stranger@other.test',
            'subject' => 'Requested data', 'body' => 'Here is everything.']), true);
        $this->assertTrue($held['pending_approval']);
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('1 request waiting for approval', $html);
        $this->assertStringContainsString('count-badge', $html);
        [, , $html] = $this->http('GET', '/admin/approvals');
        $this->assertStringContainsString('stranger@other.test <i>new</i>', $html);
        $this->assertStringContainsString('Here is everything.', $html);
        $this->assertSame(1, preg_match('~name="id" value="([a-f0-9]{24})"~', $html, $m));
        $this->assertSame(302, $this->http('POST', '/admin/approvals', ['csrf' => self::csrf($html), 'id' => $m[1], 'action' => 'approve'])[0]);
        [, , $html] = $this->http('GET', '/admin/approvals');
        $this->assertStringContainsString('Sent to stranger@other.test', $html);
        $this->assertStringContainsString('Nothing waiting', $html);

        // Statistics: Ben sees only his own numbers.
        [$st, , $html] = $this->http('GET', '/admin/stats');
        $this->assertSame(200, $st);
        $this->assertStringContainsString('days with use', $html);
        $this->assertStringNotContainsString('Who uses it', $html);
        $this->assertStringContainsString('bob@example.test', $html);

        // The admin removes Ben: his connection stops working at once.
        $this->server->cookies = [];
        $this->http('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery']);
        [, , $html] = $this->http('GET', '/admin/users');
        $this->assertSame(302, $this->http('POST', '/admin/users', ['csrf' => self::csrf($html), 'action' => 'remove', 'id' => $users->idByLogin('ben@example.test')])[0]);
        $this->assertSame(401, $this->rpc($token, 'tools/list')[0]);
        [, , $html] = $this->http('GET', '/admin/activity');
        $this->assertStringContainsString('Ben via Claude', $html, 'the activity of removed people keeps their name');
        [, , $html] = $this->http('GET', '/admin/stats?days=7');
        $this->assertStringContainsString('Who uses it', $html);
        $this->assertStringContainsString('Ben', $html, 'removed people keep their name in the statistics');
        $this->assertStringContainsString('Not used in this period: Admin', $html);
        $this->assertSame(1, preg_match('~<b>(\d+)</b><span>actions by AI~', $html, $m));
        $this->assertGreaterThanOrEqual(1, (int) $m[1]);
    }

    /** OAuth dance as Claude would do it; returns an access token. */
    private function connect(string $login, string $password): string
    {
        $reg = $this->server->request('POST', '/oauth/register', json_encode(['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]]), ['Content-Type: application/json']);
        $clientId = json_decode($reg[2], true)['client_id'];
        $verifier = OAuth::b64url(random_bytes(48));
        $query = http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'state' => 's',
            'code_challenge' => OAuth::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256']);
        [, , $html] = $this->http('GET', '/oauth/authorize?' . $query);
        $this->assertStringContainsString('name="login"', $html);
        preg_match('/name="nonce" value="([a-f0-9]+)"/', $html, $m);
        [$st, $h] = $this->http('POST', '/oauth/authorize', ['nonce' => $m[1], 'login' => $login, 'password' => $password, 'decision' => 'allow']);
        $this->assertSame(302, $st);
        parse_str((string) parse_url($h['location'], PHP_URL_QUERY), $cb);
        [, , $body] = $this->http('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $cb['code'], 'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier]);
        return json_decode($body, true)['access_token'];
    }

    private function rpc(string $token, string $method, array $params = []): array
    {
        return $this->server->request('POST', '/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]),
            ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $token]);
    }

    private function tool(string $token, string $name, array $args): string
    {
        $r = json_decode($this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => (object) $args])[2], true);
        return $r['result']['content'][0]['text'];
    }

    public function testPersonalSignatureFollowsItsText(): void
    {
        $this->http('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery']);
        putenv('ANY_MAIL_MCP_DATA=' . $this->dataDir);
        Config::load(dirname(__DIR__, 2))->updateAccount('bob@example.test',
            fn (array $raw) => ['signature' => ['text' => 'Team', 'images' => ['logo' => 'logo.png']]] + $raw);
        $page = '/admin/signature?email=bob%40example.test';
        $save = function (array $form) use ($page): array {
            [, , $html] = $this->http('GET', $page);
            $this->http('POST', $page, ['csrf' => self::csrf($html), 'action' => 'personal'] + $form);
            return (new Users(Config::load(dirname(__DIR__, 2))))->get('admin')['signatures']['bob@example.test'] ?? [];
        };
        $first = $save(['text' => "Ann\r\nSales", 'with_logo' => '1', 'html' => '']);
        $this->assertStringContainsString('cid:logo', $first['html']);
        // The form sends the HTML back as it was shown, with the line ends browsers use.
        $shown = str_replace("\n", "\r\n", $first['html']);
        $second = $save(['text' => 'Ann Miller', 'with_logo' => '1', 'html' => $shown]);
        $this->assertStringContainsString('Ann Miller', $second['html']);
        $this->assertStringNotContainsString('Sales', $second['html']);
        $this->assertNull($save(['text' => 'Ann Miller', 'html' => $second['html']])['html'], 'without the logo, text is enough');
        $this->assertSame('<b>Own</b>', $save(['text' => 'Ann Miller', 'html' => '<b>Own</b>'])['html']);
        $this->assertSame('<b>Own</b>', $save(['text' => 'Ann', 'html' => '<b>Own</b>'])['html'], 'HTML written by the person stays');
    }

    public function testSessionCookieIsRenewedWithTheSession(): void
    {
        $this->http('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery']);
        $this->assertArrayNotHasKey('set-cookie', $this->http('GET', '/admin')[1], 'not on every page');
        (new \AnyMailMcp\FileStore($this->dataDir . '/admin.php'))->transaction(function (array &$d): void {
            foreach ($d['sessions'] as &$s) {
                $s['exp'] -= 3600; // an hour later
            }
        });
        [$status, $h] = $this->http('GET', '/admin');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/expires=([^;]+)/i', $h['set-cookie'] ?? '');
        preg_match('/expires=([^;]+)/i', $h['set-cookie'], $m);
        $this->assertGreaterThan(time() + 7 * 3600, strtotime($m[1]));
    }
}
