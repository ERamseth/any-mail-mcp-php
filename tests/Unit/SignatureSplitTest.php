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

    public function testPlainTextKeepsLinkAddresses(): void
    {
        $t = \AnyMailMcp\Mail\Signature::plainText('<a href="https://example.com"><img src="cid:logo"></a><b>Anna</b><br><a href="https://example.com">example.com</a> · '
            . '<a href="tel:+41795339799">+41 79 533 97 99</a><br><a href="https://shop.example.com/duel?c=1">Zum Duell →</a>');
        $this->assertSame("Anna\nexample.com · +41 79 533 97 99\nZum Duell → (https://shop.example.com/duel?c=1)", $t);
    }
}
