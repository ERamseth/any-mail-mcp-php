<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Admin\Signatures;
use PHPUnit\Framework\TestCase;

final class SignatureSplitTest extends TestCase
{
    public function testSplitsOnlyAtSeparatorLines(): void
    {
        $this->assertSame(['<b>A</b>'], Signatures::split(" <b>A</b>\n"));
        $this->assertSame(['<b>A</b>', '<b>B</b>', 'C'], Signatures::split("<b>A</b>\n\n<!-- next variant -->\n<b>B</b>\n  <!-- next variant -->  \nC"));
        $this->assertSame(['A', 'B'], Signatures::split("A\r\n<!-- next variant -->\r\nB"), 'browsers send CRLF');
        $this->assertSame(['x <!-- next variant --> y'], Signatures::split('x <!-- next variant --> y'), 'inline comment is not a separator');
    }
}
