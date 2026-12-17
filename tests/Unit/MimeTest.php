<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Mail\Invite;
use AnyMailMcp\Mail\Mime;
use AnyMailMcp\Mail\Signature;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

final class MimeTest extends TestCase
{
    public function testAddressListParsesNamesAndDeduplicates(): void
    {
        $this->assertSame(['a@x.ch', 'b@y.ch'], Mime::addressList('A <a@x.ch>, b@y.ch; A@x.ch', 'to'));
        $this->assertSame([], Mime::addressList('', 'to'));
    }

    public function testRejectsHeaderInjection(): void
    {
        $this->expectException(UserError::class);
        Mime::addressList("a@x.ch\r\nBcc: evil@x.ch", 'to');
    }

    public function testBuildsMultipartWithUtf8AttachmentName(): void
    {
        $msg = Mime::build('me@x.ch', 'Grüezi AG', [
            'to' => ['you@y.ch'], 'cc' => [], 'subject' => 'Offerte Müller', 'body' => 'Hallo', 'html' => '<p>Hallo</p>',
            'attachments' => [['name' => 'Übersicht.csv', 'mime' => 'text/csv', 'data' => "a;b\n1;2\n"]],
        ]);
        $this->assertStringContainsString('Subject: =?UTF-8?B?', $msg);
        $this->assertStringContainsString('multipart/mixed', $msg);
        $this->assertStringContainsString('multipart/alternative', $msg);
        $this->assertStringContainsString("filename*=UTF-8''%C3%9Cbersicht.csv", $msg);
        $this->assertStringNotContainsString('Bcc:', $msg);
    }

    public function testLongHeadersAreFoldedAndDraftsMayHaveNoRecipient(): void
    {
        $to = array_map(fn ($i) => "person$i@example.com", range(1, 60));
        $subject = str_repeat('Grüsse aus Zürich – 東京 ', 20);
        $raw = Mime::build('a@x.test', 'Zoë Müller', ['to' => $to, 'cc' => ['c@x.test'], 'subject' => $subject, 'body' => 'hi', 'attachments' => []]);
        $this->assertLessThanOrEqual(998, max(array_map('strlen', explode("\r\n", $raw))), 'RFC 5322 line limit');
        $m = \ZBateson\MailMimeParser\Message::from($raw, false);
        $this->assertSame($subject, $m->getSubject());
        $this->assertCount(60, $m->getHeader('to')->getAddresses());
        $this->assertSame($subject, Mime::decodeHeader(Mime::parseHeaders(explode("\r\n\r\n", $raw)[0])['subject']));

        $draft = Mime::build('a@x.test', 'A', ['to' => [], 'subject' => 'Notes', 'body' => 'x', 'attachments' => []]);
        $this->assertStringNotContainsString("\r\nTo:", $draft);
    }

    public function testLongAsciiSubjectAndLongFilenameStayUnderTheLineLimit(): void
    {
        $subject = trim(str_repeat('Quarterly report and planning notes ', 30));
        $long = str_repeat('日本語の長いファイル名', 9) . '.pdf';
        $raw = Mime::build('a@x.test', 'A', ['to' => ['b@x.test'], 'subject' => $subject, 'body' => 'hi', 'attachments' => [
            ['name' => $long, 'mime' => 'application/pdf', 'data' => 'PDF'],
            ['name' => 'plain name.pdf', 'mime' => 'application/pdf', 'data' => 'PDF'],
        ]]);
        $this->assertLessThanOrEqual(998, max(array_map('strlen', explode("\r\n", $raw))), 'RFC 5322 line limit');
        $m = \ZBateson\MailMimeParser\Message::from($raw, false);
        $this->assertSame($subject, $m->getSubject());
        $this->assertSame($subject, Mime::parseHeaders(explode("\r\n\r\n", $raw)[0])['subject']);
        $this->assertSame([$long, 'plain name.pdf'], array_map(fn ($p) => $p->getFilename(), $m->getAllAttachmentParts()));
    }

    public function testParseHeadersUnfolds(): void
    {
        $h = Mime::parseHeaders("Subject: one\r\n two\r\nReferences: <a@b>\r\n <c@d>\r\n");
        $this->assertSame('one two', $h['subject']);
        $this->assertSame(['<a@b>', '<c@d>'], Mime::messageIds($h['references']));
    }

    public function testHtmlToText(): void
    {
        $this->assertSame("Hallo\n\nWelt\n\n- eins", Mime::htmlToText('<style>x{}</style><p>Hallo</p><p>Welt</p><ul><li>eins</li></ul>'));
    }

    public function testSafeFilenameStripsPaths(): void
    {
        $this->assertSame('passwd', Mime::safeFilename('../../etc/passwd'));
        $this->expectException(UserError::class);
        Mime::safeFilename('..');
    }

    public function testInviteParseAndReply(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nUID:abc-1\r\nSUMMARY:Planung\\, Q3\r\nDTSTART:20261201T090000Z\r\n"
            . "ORGANIZER:mailto:boss@x.ch\r\nATTENDEE;CN=Me;PARTSTAT=NEEDS-ACTION:mailto:me@x.ch\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $inv = Invite::parse($ics);
        $this->assertSame('REQUEST', $inv['method']);
        $this->assertSame('Planung, Q3', $inv['summary']);
        $this->assertSame('boss@x.ch', $inv['organizer']);
        $reply = Invite::reply($inv, 'me@x.ch', 'ACCEPTED', 'Gern');
        $this->assertStringContainsString('METHOD:REPLY', $reply);
        $this->assertStringContainsString('ATTENDEE;PARTSTAT=ACCEPTED;CN="Me":mailto:me@x.ch', $reply);
        $this->assertStringContainsString('COMMENT:Gern', $reply);
        $this->assertArrayNotHasKey('_raw', Invite::public($inv));
    }

    public function testSignatureLinksLogoByDefaultAndEmbedsOnRequest(): void
    {
        $dir = sys_get_temp_dir() . '/amm-sig-' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents($dir . '/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $sig = new Signature($dir, 'https://mail.example.com');
        $acc = ['signature' => ['text' => 'Anna', 'html' => '<img src="cid:logo" width="150"> Anna', 'variants' => [],
            'images' => ['logo' => 'logo.png'], 'images_mode' => 'link']];
        $c = $sig->apply($acc, ['body' => 'Hallo', 'html' => null]);
        $this->assertStringContainsString("Hallo\n\n-- \nAnna", $c['body']);
        $this->assertStringContainsString('https://mail.example.com/signature-assets/logo.png?v=', $c['html']);
        $this->assertArrayNotHasKey('inline', $c);

        $acc['signature']['images_mode'] = 'embed';
        $c = $sig->apply($acc, ['body' => 'Hallo', 'html' => '<p>Hallo</p>']);
        $this->assertCount(1, $c['inline']);
        $this->assertStringContainsString('cid:' . $c['inline'][0]['cid'], $c['html']);
        $msg = Mime::build('me@x.ch', '', ['to' => ['y@y.ch'], 'subject' => 's'] + $c + ['attachments' => []]);
        $this->assertStringContainsString('multipart/related', $msg);
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function testAddressInADisplayNameIsNotAnAddress(): void
    {
        $m = \ZBateson\MailMimeParser\Message::from("To: \"eve@evil.test\" <dan@corp.test>, bob@corp.test\r\n\r\n", false);
        $this->assertSame(['dan@corp.test', 'bob@corp.test'], Mime::headerAddresses($m->getHeader('to')));
        $this->assertSame([], Mime::headerAddresses($m->getHeader('cc')));
    }

    public function testNamesWithCommasStayOneRecipient(): void
    {
        $this->assertSame(['john@x.com', 'b@y.ch'], Mime::addressList('"Doe, John" <john@x.com>; b@y.ch', 'to'));
        foreach (['attacker@evil.com, Boss', 'Doe, John', 'a "quoted" <x@y.z> name', 'back\\slash, x'] as $name) {
            $shown = Mime::display($name, 'boss@corp.com'); // as the AI reads it, and passes it on
            $this->assertSame(['boss@corp.com'], Mime::addressList($shown, 'to'), $shown);
        }
        $this->assertSame('Alice <alice@x.ch>', Mime::display('Alice', 'alice@x.ch'));
        $this->expectException(UserError::class);
        $this->expectExceptionMessage('double quotes');
        Mime::addressList('Doe, John <john@x.com>', 'to');
    }

    public function testTableCellsAreKeptApart(): void
    {
        $this->assertSame("Total\t25.00", Mime::htmlToText('<table><tr><td>Total</td><td>25.00</td></tr></table>'));
    }

    public function testInvitationTimeZoneAndQuotedParameters(): void
    {
        $i = Invite::parse("BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nUID:1\r\nDTSTART;TZID=\"(UTC+01:00) Bern\":20261215T090000\r\n"
            . "DTEND:20261215T090000Z\r\nORGANIZER;SENT-BY=\"mailto:office@x.ch\";CN=Boss:mailto:boss@x.ch\r\n"
            . "ATTENDEE;CN=\"Doe; PARTSTAT=DECLINED\";PARTSTAT=ACCEPTED:mailto:doe@x.ch\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
        $p = Invite::public($i);
        $this->assertSame(['20261215T090000', '(UTC+01:00) Bern'], [$p['start'], $p['start_timezone']]);
        $this->assertSame(['20261215T090000Z', 'UTC'], [$p['end'], $p['end_timezone']]);
        $this->assertSame('boss@x.ch', $p['organizer']);
        $this->assertSame([['email' => 'doe@x.ch', 'name' => 'Doe; PARTSTAT=DECLINED', 'status' => 'ACCEPTED']], $p['attendees']);
    }
}
