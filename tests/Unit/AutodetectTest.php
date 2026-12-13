<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Setup\Autodetect;
use PHPUnit\Framework\TestCase;

final class AutodetectTest extends TestCase
{
    private const XML = <<<'XML'
<?xml version="1.0"?>
<clientConfig version="1.1">
  <emailProvider id="example.com">
    <incomingServer type="pop3"><hostname>pop.example.com</hostname><port>995</port><socketType>SSL</socketType><username>%EMAILADDRESS%</username></incomingServer>
    <incomingServer type="imap"><hostname>imap.example.com</hostname><port>143</port><socketType>STARTTLS</socketType><username>%EMAILLOCALPART%</username></incomingServer>
    <incomingServer type="imap"><hostname>IMAP.example.com</hostname><port>993</port><socketType>SSL</socketType><username>%EMAILLOCALPART%</username></incomingServer>
    <outgoingServer type="smtp"><hostname>smtp.example.com</hostname><port>25</port><socketType>plain</socketType><username>%EMAILADDRESS%</username></outgoingServer>
    <outgoingServer type="smtp"><hostname>smtp.example.com</hostname><port>587</port><socketType>STARTTLS</socketType><username>%EMAILADDRESS%</username></outgoingServer>
  </emailProvider>
</clientConfig>
XML;

    public function testPrefersEncryptedServersAndFillsUsername(): void
    {
        $r = Autodetect::parseConfig(self::XML, 'anna@example.com');
        $this->assertSame(['host' => 'imap.example.com', 'port' => 993, 'encryption' => 'ssl', 'username' => 'anna'], $r['imap']);
        $this->assertSame(['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls', 'username' => 'anna@example.com'], $r['smtp']);
    }

    public function testRejectsIncompleteOrForeignDocuments(): void
    {
        $this->assertNull(Autodetect::parseConfig(null, 'a@b.ch'));
        $this->assertNull(Autodetect::parseConfig('<html>Not found</html>', 'a@b.ch'));
        $onlyImap = preg_replace('~<outgoingServer.*</outgoingServer>~s', '', self::XML);
        $this->assertNull(Autodetect::parseConfig($onlyImap, 'a@b.ch'));
        $badHost = str_replace('smtp.example.com', 'smtp example;com', self::XML);
        $this->assertNull(Autodetect::parseConfig($badHost, 'a@b.ch'));
    }

    public function testHostValidation(): void
    {
        $this->assertTrue(Autodetect::validHost('localhost'));
        $this->assertTrue(Autodetect::validHost('mail.example.ch'));
        $this->assertFalse(Autodetect::validHost('mail..example.ch'));
        $this->assertFalse(Autodetect::validHost('-bad.example.ch'));
        $this->assertFalse(Autodetect::validHost('evil.com/path'));
        $this->assertTrue(Autodetect::validDomain('example.ch'));
        $this->assertFalse(Autodetect::validDomain('localhost'));
    }
}
