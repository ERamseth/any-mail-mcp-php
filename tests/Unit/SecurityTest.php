<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Config;
use AnyMailMcp\OAuth;
use AnyMailMcp\Tests\Integration\TestEnv;
use AnyMailMcp\Users;
use PHPUnit\Framework\TestCase;

/** Login limits, token expiry and the automatic move of the data folder. */
final class SecurityTest extends TestCase
{
    private string $dir;
    private Config $cfg;

    protected function setUp(): void
    {
        $this->dir = TestEnv::dataDir();
        $this->cfg = TestEnv::install($this->dir);
        (new Users($this->cfg))->migrateLegacy();
        (new Users($this->cfg))->create('Ben', 'ben@example.test', 'user', [], 'bens long password');
    }

    protected function tearDown(): void
    {
        TestEnv::rmrf($this->dir);
        putenv('ANY_MAIL_MCP_DATA');
    }

    public function testFailedLoginsLockOnlyThatIpOrThatLogin(): void
    {
        $oauth = OAuth::forConfig($this->cfg);
        for ($i = 0; $i < 5; $i++) {
            $oauth->checkLogin('10.0.0.1', 'admin', 'wrong');
        }
        $this->assertNull($oauth->checkLogin('10.0.0.1', 'ben@example.test', 'bens long password')[0], 'that address is blocked');
        $this->assertNotNull($oauth->checkLogin('10.0.0.2', 'ben@example.test', 'bens long password')[0], 'others are not');

        // Many addresses guessing one login: that login waits, everyone else can still sign in.
        for ($i = 0; $i < 20; $i++) {
            $oauth->checkLogin('10.1.0.' . $i, 'admin', 'wrong');
        }
        $this->assertNull($oauth->checkLogin('10.9.9.9', 'admin', 'correct horse battery')[0]);
        $this->assertNotNull($oauth->checkLogin('10.9.9.9', 'ben@example.test', 'bens long password')[0]);
    }

    public function testClientIpIsTheAddressTheProxyAdded(): void
    {
        $this->cfg->set('trust_proxy', true);
        $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 5.6.7.8'; // the client wrote the first one itself
        try {
            $this->assertSame('5.6.7.8', \AnyMailMcp\Http::clientIp($this->cfg));
        } finally {
            unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR']);
        }
    }

    public function testRegistrationFloodCannotBlockNewApps(): void
    {
        $oauth = OAuth::forConfig($this->cfg);
        for ($i = 0; $i < 200; $i++) {
            $this->assertNotNull($oauth->createClient('Spam ' . $i, ['https://claude.ai/cb'], 'none', '10.2.' . intdiv($i, 20) . '.1'));
        }
        // Full of clients nobody ever used: the oldest makes room.
        $this->assertNotNull($oauth->createClient('Claude', ['https://claude.ai/cb'], 'none', '10.3.0.1'));
        $ids = array_keys((new \AnyMailMcp\FileStore($this->dir . '/oauth.php'))->transaction(fn (array &$d) => $d['clients']));
        $this->assertCount(200, $ids);
    }

    public function testRedirectHostCannotBeDisguised(): void
    {
        $oauth = OAuth::forConfig($this->cfg);
        foreach (['https://claude.ai/api/mcp/auth_callback', 'https://chatgpt.com/connector_platform_oauth_redirect',
            'http://localhost:6274/oauth/callback', 'http://127.0.0.1:33418/', 'https://claude.ai?x=1'] as $ok) {
            $this->assertTrue($oauth->redirectAllowed($ok), $ok);
        }
        foreach (['https://evil.com\\@claude.ai/cb', 'http://evil.com\\@localhost/', 'https://evil.com\\.claude.ai/',
            'https://user@claude.ai/cb', 'https://evil.com#@claude.ai/', 'https://claude.ai /cb', "https://claude.ai\t/cb",
            'https://evil.com%2f@claude.ai/', 'https://evil.com/claude.ai', 'http://claude.ai/cb'] as $bad) {
            $this->assertFalse($oauth->redirectAllowed($bad), $bad);
        }
        // Out of the box only Claude's own hosts may sign in; an admin adds the others.
        $this->cfg->set('oauth_redirect_hosts', null);
        $this->assertSame(['claude.ai', 'claude.com'], $this->cfg->redirectHosts());
        $oauth = OAuth::forConfig($this->cfg);
        foreach (['https://claude.ai/api/mcp/auth_callback' => true, 'https://claude.com/cb' => true, 'https://chatgpt.com/connector_platform_oauth_redirect' => false,
            'http://localhost:6274/oauth/callback' => false, 'http://127.0.0.1:33418/' => false] as $uri => $allowed) {
            $this->assertSame($allowed, $oauth->redirectAllowed($uri), $uri);
        }
    }

    public function testSavingDoesNotUndoWhatAnotherRequestSaved(): void
    {
        $slow = Config::load(dirname(__DIR__, 2));   // e.g. a mailbox save waiting on its connection test
        $other = Config::load(dirname(__DIR__, 2));
        $ben = (new Users($other))->idByLogin('ben@example.test');
        (new Users($other))->remove($ben);
        $other->set('api_tokens', ['h1' => ['name' => 'x', 'created' => 1, 'user' => 'admin']]);
        $other->save();

        $slow->updateAccount('alice@example.test', fn (array $raw) => ['name' => 'Alice Renamed'] + $raw);
        (new Users($slow))->setMailboxUsers('bob@example.test', []);

        $now = Config::load(dirname(__DIR__, 2));
        $this->assertNull((new Users($now))->idByLogin('ben@example.test'), 'the removed person stays removed');
        $this->assertArrayHasKey('h1', $now->get('api_tokens'));
        $this->assertSame('Alice Renamed', $now->accounts()['alice@example.test']['name']);
        $this->assertArrayHasKey('bob@example.test', $now->accounts());
    }

    public function testPasswordChangeEndsAccessTokens(): void
    {
        $ben = (new Users($this->cfg))->idByLogin('ben@example.test');
        $bens = OAuth::createApiToken($this->cfg, 'laptop', $ben);
        $admins = OAuth::createApiToken($this->cfg, 'ci', 'admin');
        $oauth = OAuth::forConfig($this->cfg);
        $this->assertNotNull($oauth->authenticate($bens));
        (new Users($this->cfg))->setPassword($ben, 'a new long password');
        $fresh = OAuth::forConfig(Config::load(dirname(__DIR__, 2)));
        $this->assertNull($fresh->authenticate($bens));
        $this->assertNotNull($fresh->authenticate($admins), 'other people keep theirs');
    }

    public function testPersonWithAnAllDigitIdCanSignIn(): void
    {
        [$id] = (new Users($this->cfg))->create('New', 'new@example.test', 'user', [], 'a long password here');
        $this->assertDoesNotMatchRegularExpression('/^\d+$/', $id, 'new ids are never all digits');

        // Older installations may have one: PHP turns such array keys into ints.
        $users = $this->cfg->get('users');
        $users['123456789012'] = ['name' => 'Digits', 'login' => 'digits@example.test', 'role' => 'admin',
            'password_hash' => password_hash('digits long password', PASSWORD_DEFAULT), 'mailboxes' => ['alice@example.test']];
        $this->cfg->set('users', $users);
        $this->cfg->save();
        $u = new Users(Config::load(dirname(__DIR__, 2)));
        $this->assertSame('123456789012', $u->verify('digits@example.test', 'digits long password'));
        $this->assertSame('123456789012', $u->idByLogin('digits@example.test'));
        $this->assertContains('123456789012', $u->usersOf('alice@example.test'));
        $this->assertFalse($u->isLastAdmin('123456789012'), 'the legacy admin is an admin too');
        $u->remove('admin');
        $this->assertTrue($u->isLastAdmin('123456789012'));
    }

    public function testExpiredApiTokenIsRefused(): void
    {
        $this->cfg->set('api_tokens', [
            hash('sha256', 'amm_old') => ['name' => 'old', 'user' => 'admin', 'expires' => time() - 1],
            hash('sha256', 'amm_new') => ['name' => 'new', 'user' => 'admin', 'expires' => time() + 60],
            hash('sha256', 'amm_any') => ['name' => 'any', 'user' => 'admin'],
        ]);
        $oauth = OAuth::forConfig($this->cfg);
        $this->assertNull($oauth->authenticate('amm_old'));
        $this->assertNotNull($oauth->authenticate('amm_new'));
        $this->assertNotNull($oauth->authenticate('amm_any'));
    }

    public function testDataDirStaysInsideWhenWebRootUnknown(): void
    {
        putenv('ANY_MAIL_MCP_DATA');
        $app = $this->dir . '/site/app';
        mkdir($app . '/data', 0700, true);
        unset($_SERVER['DOCUMENT_ROOT']);
        $this->assertSame($app . '/data', Config::locateDataDir($app));
        $this->assertDirectoryDoesNotExist($this->dir . '/site/app-data');
    }

    public function testGuessesAtTheSameTimeCountToo(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$c = AnyMailMcp\Config::load(' . var_export(dirname(__DIR__, 2), true) . ');'
            . 'echo AnyMailMcp\OAuth::forConfig($c)->checkLogin("10.5.0.1", "admin", "wrong")[1];';
        $procs = [];
        for ($i = 0; $i < 12; $i++) {
            $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes, null, ['ANY_MAIL_MCP_DATA' => $this->dir] + getenv());
            $procs[] = [$p, $pipes[1]];
        }
        $answers = [];
        foreach ($procs as [$p, $out]) {
            $answers[] = (string) stream_get_contents($out);
            proc_close($p);
        }
        $this->assertCount(5, array_filter($answers, fn ($a) => str_contains($a, 'not correct')), implode("\n", $answers));
    }

    public function testSuccessfulSignInsDoNotCountAsFailures(): void
    {
        $oauth = OAuth::forConfig($this->cfg);
        for ($i = 0; $i < 7; $i++) {
            $this->assertNotNull($oauth->checkLogin('10.6.0.1', 'ben@example.test', 'bens long password')[0]);
        }
    }

    public function testMailboxAccessDoesNotUndoANewPassword(): void
    {
        $slow = Config::load(dirname(__DIR__, 2));
        $other = new Users(Config::load(dirname(__DIR__, 2)));
        $ben = $other->idByLogin('ben@example.test');
        $other->setPassword($ben, 'a new long password');
        $other->update($ben, ['role' => 'admin']);
        (new Users($slow))->setMailboxUsers('bob@example.test', [$ben]);

        $now = new Users(Config::load(dirname(__DIR__, 2)));
        $this->assertSame($ben, $now->verify('ben@example.test', 'a new long password'));
        $this->assertSame('admin', $now->get($ben)['role']);
        $this->assertContains($ben, $now->usersOf('bob@example.test'));
    }

    public function testAnEmptyFolderNextToTheAppDoesNotHideTheSettings(): void
    {
        putenv('ANY_MAIL_MCP_DATA');
        $app = $this->dir . '/app';
        mkdir($app . '/data', 0700, true);
        mkdir($app . '-data', 0700);
        $this->assertSame($app . '-data', Config::load($app)->dataDir, 'a new installation uses it');
        file_put_contents($app . '/data/config.php', '<?php return ["x" => 1];');
        $this->assertSame(1, Config::load($app)->get('x'));
        rename($app . '/data/config.php', $app . '-data/config.php');
        $this->assertSame($app . '-data', Config::load($app)->dataDir);
    }

    public function testSetCommandRefusesWhatIsNotJson(): void
    {
        $set = function (string ...$args): array {
            $p = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/amm', 'set', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
                null, ['ANY_MAIL_MCP_DATA' => $this->dir] + getenv());
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            return [proc_close($p), $out];
        };
        $this->assertSame([0, "Saved.\n"], $set('public_url', '"https://mail.example.test"'));
        foreach ([['public_url', 'https://mail.example.test'], ['public_url']] as $wrong) {
            [$status, $out] = $set(...$wrong);
            $this->assertSame(1, $status);
            $this->assertStringNotContainsString('Saved.', $out);
        }
        $this->assertSame('https://mail.example.test', Config::load(dirname(__DIR__, 2))->get('public_url'));
    }
}
