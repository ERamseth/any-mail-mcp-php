<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Mail\AttachmentReader;
use AnyMailMcp\Mail\BodyText;
use AnyMailMcp\Mail\Imap;
use AnyMailMcp\Mail\ImapConnection;
use AnyMailMcp\Mail\PublicProviders;
use AnyMailMcp\Mail\SendGuard;
use AnyMailMcp\Mail\Smtp;
use AnyMailMcp\Setup\ProviderHints;
use DirectoryTree\ImapEngine\Mailbox;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use ZipArchive;

/** Reading files and messages, the preview for approvals, and unusual mail servers. */
final class ReadingTest extends TestCase
{
    public function testWordFileKeepsTabsAndLineBreaks(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'amm');
        $z = new ZipArchive();
        $z->open($file, ZipArchive::OVERWRITE);
        $z->addFromString('word/document.xml', '<w:document xmlns:w="urn:w"><w:body><w:p><w:pPr><w:tabs><w:tab w:val="left"/></w:tabs></w:pPr>'
            . '<w:r><w:t>Qty 1</w:t></w:r><w:r><w:tab/><w:t>25.00</w:t><w:br/><w:t>Thanks</w:t></w:r></w:p></w:body></w:document>');
        $z->close();
        $r = AttachmentReader::text((string) file_get_contents($file), 'x.docx');
        unlink($file);
        $this->assertSame("Qty 1\t25.00\nThanks\n", $r['text']);
    }

    public function testScannedPdfDoesNotExhaustTheMemory(): void
    {
        // Ten pages, each one picture of 24 MB when unpacked; read by a PHP with the usual limit of 128 MB.
        $picture = (string) gzcompress(str_repeat("\xff", 24_000_000), 9);
        $pdf = "%PDF-1.4\n";
        $objects = ['<</Type/Catalog/Pages 2 0 R>>', '<</Type/Pages/Count 10/Kids[' . implode(' ', array_map(fn ($i) => (3 + 2 * $i) . ' 0 R', range(0, 9))) . ']>>'];
        for ($i = 0; $i < 10; $i++) {
            $objects[] = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 600 800]/Resources<</XObject<</I ' . (4 + 2 * $i) . ' 0 R>>>>>>';
            $objects[] = '<</Type/XObject/Subtype/Image/Width 4000/Height 6000/ColorSpace/DeviceGray/BitsPerComponent 8/Filter/FlateDecode/Length '
                . strlen($picture) . ">>\nstream\n" . $picture . "\nendstream";
        }
        $at = [];
        foreach ($objects as $i => $o) {
            $at[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $o . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($at) + 1) . "\n0000000000 65535 f \n" . implode('', array_map(fn ($a) => sprintf("%010d 00000 n \n", $a), $at))
            . 'trailer<</Size ' . (count($at) + 1) . "/Root 1 0 R>>\nstartxref\n$xref\n%%EOF";
        $file = tempnam(sys_get_temp_dir(), 'amm');
        file_put_contents($file, $pdf);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', '-r', 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'echo AnyMailMcp\Mail\AttachmentReader::text(file_get_contents(' . var_export($file, true) . '), "scan.pdf")["text_status"];'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($p);
        unlink($file);
        $this->assertSame('no_text_layer', $out);
    }

    public function testTextPartsAreJoinedLikeAMailProgramShowsThem(): void
    {
        $plain = fn (string $t) => ['text' => $t, 'html' => null];
        $html = fn (string $h) => ['text' => null, 'html' => $h];
        $this->assertSame($plain("before\nafter"), BodyText::join('mixed', [$plain('before'), $plain('after')]));
        $this->assertSame(['text' => 'a', 'html' => '<p>b</p>'], BodyText::join('alternative', [$plain('a'), $html('<p>b</p>')]));
        $j = BodyText::join('mixed', [BodyText::join('alternative', [$plain('a'), $html('<html><head><style>.x{}</style></head><body class="c"><p>b</p></body></html>')]),
            $plain('list <footer>')]);
        $this->assertSame("a\nlist <footer>", $j['text']);
        $this->assertSame('<style>.x{}</style><div class="c"><p>b</p></div>' . "\n<div>list &lt;footer&gt;</div>", $j['html']);
    }

    public function testApprovalShowsAllTextOrSaysWhatIsMissing(): void
    {
        $mail = "To: x@y.z\r\nSubject: s\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n"
            . "--b\r\nContent-Type: text/plain\r\n\r\nFirst part\r\n--b\r\nContent-Type: image/png\r\nContent-Disposition: inline; filename=a.png\r\n\r\nx\r\n"
            . "--b\r\nContent-Type: text/plain\r\n\r\nSecond part with the passwords\r\n--b--\r\n";
        $this->assertStringContainsString('Second part with the passwords', SendGuard::summarize($mail)['text']);

        $long = "To: x@y.z\r\nSubject: s\r\n\r\n" . str_repeat("harmless line\r\n", 3000) . 'the passwords';
        $this->assertStringContainsString('the passwords', SendGuard::summarize($long)['text']);
        $s = SendGuard::summarize("To: x@y.z\r\nSubject: s\r\n\r\n" . str_repeat('x', 200_000) . 'the passwords');
        $this->assertStringContainsString('13 more characters', implode(' ', $s['warnings']));
    }

    public function testCountryDomainsOfPublicProvidersAreNoColleagues(): void
    {
        foreach (['gmail.com', 'yahoo.de', 'yahoo.co.uk', 'hotmail.de', 'hotmail.co.uk', 'outlook.de', 'live.de', 'gmx.fr', 'web.de', 'me.com'] as $d) {
            $this->assertTrue(PublicProviders::has($d), $d);
        }
        foreach (['example.com', 'yahoo-consulting.de', 'mygmx.de', 'outlook.example.com', 'deliver.com'] as $d) {
            $this->assertFalse(PublicProviders::has($d), $d);
        }
        $this->assertSame('Outlook.com / Microsoft 365', ProviderHints::for('a@outlook.de')[0]['provider']);
        $this->assertSame('Yahoo / AOL', ProviderHints::for('a@yahoo.co.uk')[0]['provider']);
        $this->assertSame([], ProviderHints::for('a@example.com', 'imap.example.com'));
    }

    public function testStoringAMessageWorksWithoutUidplus(): void
    {
        foreach (['TAG2 OK APPEND completed' => null, 'TAG2 OK [APPENDUID 38505 3955] APPEND completed' => 3955] as $answer => $uid) {
            $im = new Imap(['email' => 'a@x.ch']);
            $mb = new Mailbox();
            $mb->connect(ImapConnection::fake(['* OK ready', 'TAG1 OK LOGIN completed', '+ go ahead', $answer]));
            (new ReflectionProperty($im, 'mailbox'))->setValue($im, $mb);
            $this->assertSame($uid, $im->append('INBOX', "Subject: x\r\n\r\ny", ['\\Seen']), $answer);
        }
    }

    public function testSlowServerAfterTheMessageIsNotAnUnknownResult(): void
    {
        $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 20);'
            . 'fwrite($c, "220 hi\r\n"); $data = false; while (($l = fgets($c)) !== false) {'
            . 'if ($data) { if ($l === ".\r\n") { $data = false; sleep(3); fwrite($c, "250 queued\r\n"); } continue; }'
            . 'if (str_starts_with($l, "DATA")) { $data = true; fwrite($c, "354 go\r\n"); } else { fwrite($c, str_starts_with($l, "QUIT") ? "221 bye\r\n" : "250 ok\r\n"); } }';
        $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $port = (int) substr((string) strrchr(trim((string) fgets($pipes[1])), ':'), 1);
        $timeout = new ReflectionProperty(Smtp::class, 'timeout');
        $before = $timeout->getValue();
        $timeout->setValue(null, 1);
        try {
            $r = Smtp::send(['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => '', 'password' => '', 'validate_cert' => false],
                'a@x.ch', ['b@x.ch'], "Subject: x\r\n\r\ny");
        } finally {
            $timeout->setValue(null, $before);
            proc_terminate($p);
            proc_close($p);
        }
        $this->assertTrue($r['sent'], json_encode($r));
    }
}
