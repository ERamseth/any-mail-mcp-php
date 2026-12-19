<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Crypto;
use AnyMailMcp\Tests\Integration\TestEnv;
use AnyMailMcp\Tools;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

final class ToolsValidationTest extends TestCase
{
    private string $dir;

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            TestEnv::rmrf($this->dir);
            putenv('ANY_MAIL_MCP_DATA');
        }
    }

    public function testLimitValidationAndDescription(): void
    {
        $this->dir = TestEnv::dataDir();
        $tools = Tools::create(TestEnv::install($this->dir), new Crypto($this->dir), 'https://mail.example.test');
        $def = array_column($tools->list(), null, 'name')['list_messages'];
        $schema = ((array) $def['inputSchema']['properties'])['limit'];
        $this->assertStringContainsString('1–100, default 20', $def['description']);
        $this->assertStringContainsString('1–100, default 20', $schema['description']);
        $check = new \ReflectionMethod(Tools::class, 'checkType');
        foreach ([1, 100] as $value) {
            $check->invoke($tools, 'limit', $value, $schema);
        }
        foreach ([0, 150, '20', 1.5] as $value) {
            try {
                $tools->call('list_messages', ['account' => 'alice@example.test', 'limit' => $value]);
                $this->fail('Invalid limit accepted');
            } catch (UserError $e) {
                $expected = is_int($value)
                    ? 'Invalid value for limit (expected integer between 1 and 100, received ' . $value . ')'
                    : 'Invalid value for limit (expected integer)';
                $this->assertSame($expected, $e->getMessage());
            }
        }
    }

    public function testOneSidedBoundsComeFromSchema(): void
    {
        $tools = (new \ReflectionClass(Tools::class))->newInstanceWithoutConstructor();
        $check = new \ReflectionMethod(Tools::class, 'checkType');
        foreach ([['minimum' => 0, 'value' => -1, 'expected' => 'at least 0'],
                  ['maximum' => 7, 'value' => 8, 'expected' => 'at most 7']] as $case) {
            try {
                $check->invoke($tools, 'offset', $case['value'], ['type' => 'integer'] + $case);
                $this->fail('Out-of-range integer accepted');
            } catch (UserError $e) {
                $this->assertSame('Invalid value for offset (expected integer ' . $case['expected'] . ', received ' . $case['value'] . ')', $e->getMessage());
            }
        }
    }
}
