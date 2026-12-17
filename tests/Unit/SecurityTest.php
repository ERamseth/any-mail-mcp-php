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
}
