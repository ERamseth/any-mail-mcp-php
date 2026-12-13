<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\FileStore;
use AnyMailMcp\McpServer;
use AnyMailMcp\Tests\Integration\TestEnv;
use AnyMailMcp\UpdateCheck;
use PHPUnit\Framework\TestCase;

final class UpdateCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestEnv::dataDir();
        putenv('ANY_MAIL_MCP_NO_UPDATE_CHECK'); // enabled for these tests; no network: the stored check is fresh
    }

    protected function tearDown(): void
    {
        putenv('ANY_MAIL_MCP_NO_UPDATE_CHECK=1');
        putenv('ANY_MAIL_MCP_DATA');
        TestEnv::rmrf($this->dir);
    }

    public function testParsesGithubRelease(): void
    {
        $r = UpdateCheck::parse(json_encode(['tag_name' => 'v1.2.3', 'published_at' => '2027-01-05T10:00:00Z',
            'html_url' => 'https://github.com/' . UpdateCheck::REPO . '/releases/tag/v1.2.3']));
        $this->assertSame(['version' => '1.2.3', 'url' => 'https://github.com/' . UpdateCheck::REPO . '/releases/tag/v1.2.3', 'date' => '2027-01-05'], $r);
        // a link elsewhere is never shown
        $this->assertSame('https://github.com/' . UpdateCheck::REPO . '/releases/latest',
            UpdateCheck::parse(json_encode(['tag_name' => '1.2.3', 'html_url' => 'https://evil.example/x']))['url']);
        $this->expectException(\RuntimeException::class);
        UpdateCheck::parse(json_encode(['tag_name' => '<script>']));
    }

    public function testOnlyNewerVersionsAreOffered(): void
    {
        $cfg = TestEnv::install($this->dir);
        $check = new UpdateCheck($cfg);
        foreach (['0.1.0' => false, McpServer::VERSION => false, '99.0.0' => true] as $version => $offered) {
            (new FileStore($this->dir . '/update.php'))->transaction(function (array &$d) use ($version): void {
                $d = ['checked' => time(), 'error' => null, 'latest' => ['version' => $version, 'url' => 'https://github.com/x', 'date' => null]];
            });
            $this->assertSame($offered, $check->available() !== null, $version);
        }
        $cfg->set('update_check', false);
        $this->assertNull($check->available());
        putenv('ANY_MAIL_MCP_NO_UPDATE_CHECK=1');
        $cfg->set('update_check', true);
        $this->assertNull($check->available());
    }
}
