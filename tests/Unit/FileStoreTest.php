<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\FileStore;
use AnyMailMcp\Tests\Integration\TestEnv;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FileStoreTest extends TestCase
{
    public function testFailedWriteKeepsTheOldData(): void
    {
        $dir = TestEnv::dataDir();
        $store = new FileStore($dir . '/s.php');
        try {
            $store->transaction(function (array &$d): void {
                $d['a'] = 1;
            });
            chmod($dir, 0500); // no new files: the replacement cannot be written
            try {
                $store->transaction(function (array &$d): void {
                    $d['a'] = str_repeat('x', 100_000);
                });
                $this->fail('the write must fail');
            } catch (RuntimeException) {
            }
            chmod($dir, 0700);
            $this->assertSame(['a' => 1], $store->transaction(fn (array &$d) => $d), 'still readable, unchanged');
            $this->assertTrue($store->delete());
            $this->assertFileDoesNotExist($dir . '/s.php.lock');
        } finally {
            chmod($dir, 0700);
            TestEnv::rmrf($dir);
        }
    }
}
