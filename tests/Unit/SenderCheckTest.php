<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Account;
use AnyMailMcp\Mail\SenderCheck;
use PHPUnit\Framework\TestCase;

/** Whether the mailbox's own mail server confirmed the sender of an e-mail. */
final class SenderCheckTest extends TestCase
{
    private const FROM = "From: Boss <boss@corp.test>\r\nTo: alice@example.test\r\nSubject: Scan\r\n";

    private static function problem(string $stamps, string $server = 'mx.example.test', string $rest = self::FROM): ?string
    {
        $head = $stamps . $rest;
        return SenderCheck::problem($head, (string) SenderCheck::from($head), $server);
    }

    public function testTheMailServersNoteConfirmsTheSender(): void
    {
        foreach ([
            'DMARC' => "Authentication-Results: mx.example.test;\r\n\tdkim=pass header.i=@mailer.test header.s=s1 header.b=abc;\r\n"
                . "\tspf=pass (example.test: domain of bounce@mailer.test designates 192.0.2.1 as permitted sender) smtp.mailfrom=bounce@mailer.test;\r\n"
                . "\tdmarc=pass (p=REJECT sp=REJECT dis=NONE) header.from=corp.test\r\n",
            'DKIM of the domain' => "Authentication-Results: mx.example.test; dkim=pass (2048-bit key) header.d=corp.test header.i=@corp.test; spf=softfail smtp.mailfrom=x@other.test\r\n",
            'DKIM by address' => "Authentication-Results: mx.example.test; dkim=fail header.d=other.test; dkim=pass header.i=boss@corp.test\r\n",
            'SPF of the domain' => "Authentication-Results: mx.example.test 1; spf=pass smtp.mailfrom=bounce@corp.test; dkim=none\r\n",
            'signed in' => "Authentication-Results: mx.example.test; auth=pass smtp.auth=boss@corp.test\r\n",
            'upper case and comments' => "AUTHENTICATION-RESULTS: MX.Example.Test (a (nested) comment); DMARC=PASS (ok; fine) Header.From=Corp.Test\r\n",
            'one note per check' => "Authentication-Results: mx.example.test; dmarc=none header.from=corp.test\r\nAuthentication-Results: mx.example.test; spf=none\r\n"
                . "Authentication-Results: mx.example.test;\r\n dkim=pass header.d=corp.test\r\n",
            'sealed copy of the note' => "Authentication-Results: spf=pass (sender IP is 192.0.2.1) smtp.mailfrom=corp.test; dkim=pass header.d=corp.test\r\n"
                . "ARC-Authentication-Results: i=1; mx.example.test 1; spf=pass smtp.mailfrom=corp.test; dmarc=pass action=none header.from=corp.test\r\n",
        ] as $name => $stamps) {
            $this->assertNull(self::problem($stamps), $name);
        }
        $this->assertNull(self::problem("Authentication-Results: mx.example.test; dmarc=pass header.from=<corp.test> (p=reject dis=none)\r\n"), 'domain in angle brackets');
        $this->assertNull(self::problem("Authentication-Results: mx.example.test; spf=pass (ok) client-ip=192.0.2.1; envelope-from=x@corp.test; helo=mail.corp.test;\r\n"
            . " dkim=pass header.i=@corp.test header.b=\"Ab/c+d==\"; dmarc=none\r\n"), 'parts that are no results are passed over');
        $this->assertNull(self::problem("Authentication-Results: bimi.example.test; bimi=skipped reason=\"no; dmarc (policy)\"\r\n"
            . "Authentication-Results: dmarc.example.test; dmarc=pass header.from=corp.test\r\n", '.example.test'), 'several servers of the domain');
        $this->assertNull(self::problem("Authentication-Results: atlas12.mail.example.test; dmarc=pass header.from=corp.test\r\n", '.example.test'), 'any server of the domain');
        $sub = "From: boss@news.corp.test\r\n";
        $this->assertNull(self::problem("Authentication-Results: mx.example.test; dkim=pass header.d=corp.test\r\n", 'mx.example.test', $sub), 'signed by the domain above');
    }

    public function testNothingElseDoes(): void
    {
        $pass = '; dmarc=pass header.from=corp.test; dkim=pass header.d=corp.test; spf=pass smtp.mailfrom=corp.test';
        foreach ([
            'no note' => ['', 'no sender check'],
            'a note under another name' => ["Authentication-Results: mx.evil.test$pass\r\n", 'no sender check'],
            'a name that only ends alike' => ["Authentication-Results: evilmx.example.test$pass\r\n", 'no sender check'],
            'a note without a name' => ["Authentication-Results: dmarc=pass header.from=corp.test; dkim=pass header.d=corp.test\r\n", 'no sender check'],
            'failed' => ["Authentication-Results: mx.example.test; dkim=pass header.d=corp.test; dmarc=fail header.from=corp.test\r\n", 'does not come from corp.test'],
            'signed by someone else' => ["Authentication-Results: mx.example.test; dkim=pass header.d=mailer.test; spf=pass smtp.mailfrom=bounce@mailer.test\r\n", 'did not confirm'],
            'signed by a domain below' => ["Authentication-Results: mx.example.test; dkim=pass header.d=evil.corp.test\r\n", 'did not confirm'],
            'signed by a domain that ends alike' => ["Authentication-Results: mx.example.test; dkim=pass header.d=evilcorp.test; spf=pass smtp.mailfrom=x@notcorp.test\r\n", 'did not confirm'],
            'signed by the ending only' => ["Authentication-Results: mx.example.test; dkim=pass header.d=test\r\n", 'did not confirm'],
            'checked for another sender' => ["Authentication-Results: mx.example.test; dmarc=pass header.from=evil.test\r\n", 'did not confirm'],
            'not passed' => ["Authentication-Results: mx.example.test; dkim=neutral header.d=corp.test; spf=softfail smtp.mailfrom=corp.test; dmarc=none\r\n", 'did not confirm'],
            'signed in as someone else' => ["Authentication-Results: mx.example.test; auth=pass smtp.auth=mallory@corp.test\r\n", 'did not confirm'],
            // The sender's own note comes below the mail server's: for each check the topmost counts.
            'a forged note below the real one' => ["Authentication-Results: mx.example.test; dmarc=fail header.from=corp.test; dkim=none; spf=fail smtp.mailfrom=corp.test\r\n"
                . "Received: from evil.test by mx.example.test\r\nAuthentication-Results: mx.example.test$pass\r\n", 'does not come from'],
            'a forged note for a check below the real one' => ["Authentication-Results: mx.example.test; dkim=none; spf=fail smtp.mailfrom=corp.test\r\n"
                . "Authentication-Results: mx.example.test; dkim=pass header.d=corp.test; spf=pass smtp.mailfrom=corp.test\r\n", 'did not confirm'],
            // The address the server checked is the whole word: its domain is the last one.
            'an address that starts like the trusted one' => ["Authentication-Results: mx.example.test; spf=pass smtp.mailfrom=\"x@corp.test\"@evil.test; dkim=none\r\n", 'did not confirm'],
            'a signer that starts like the trusted one' => ["Authentication-Results: mx.example.test; dkim=pass header.i=\"x@corp.test\"@evil.test\r\n", 'did not confirm'],
            // Sealed copies are passed on as they are, so the sender can add one under the server's name.
            'a forged sealed copy below the real note' => ["Authentication-Results: mx.example.test; spf=fail smtp.mailfrom=corp.test; dkim=none; dmarc=none\r\n"
                . "ARC-Authentication-Results: i=1; mx.example.test 1; auth=pass smtp.auth=boss@corp.test; dmarc=pass header.from=corp.test\r\n", 'did not confirm'],
            'a forged sealed copy below the real one' => ["Authentication-Results: spf=fail smtp.mailfrom=corp.test\r\nARC-Authentication-Results: i=2; mx.other.test; spf=fail\r\n"
                . "ARC-Authentication-Results: i=1; mx.example.test$pass\r\n", 'no sender check'],
            // A sender can also bring a sealed copy with a broken seal: the server adds none of its own then, so the
            // sender's is the topmost. The note that the server writes without its name has to agree.
            'a forged sealed copy that the server left on top' => ["Authentication-Results: spf=fail (sender IP is 192.0.2.9) smtp.mailfrom=corp.test; dkim=none;dmarc=fail action=none header.from=corp.test\r\n"
                . "ARC-Seal: i=1; a=rsa-sha256; d=example.test; s=arc; cv=fail; b=abc\r\nARC-Authentication-Results: i=1; mx.example.test 1; spf=pass smtp.mailfrom=corp.test$pass\r\n", 'does not come from'],
            'a forged sealed copy, and the server found nothing' => ["Authentication-Results: spf=softfail smtp.mailfrom=corp.test; dkim=none; dmarc=none header.from=corp.test\r\n"
                . "ARC-Authentication-Results: i=1; mx.example.test 1$pass\r\n", 'did not confirm'],
            'a sealed copy that confirms someone else' => ["Authentication-Results: spf=pass smtp.mailfrom=corp.test; dmarc=pass header.from=corp.test\r\n"
                . "ARC-Authentication-Results: i=1; mx.example.test 1; dmarc=pass header.from=evil.test\r\n", 'did not confirm'],
            'a sealed copy and a note that cannot be read' => ["Authentication-Results: spf=pass (sender IP smtp.mailfrom=corp.test\r\nARC-Authentication-Results: i=1; mx.example.test 1$pass\r\n", 'cannot be read for certain'],
            'a sealed copy alone' => ["ARC-Authentication-Results: i=1; mx.example.test 1$pass\r\n", 'no sender check'],
            'a sealed copy under a note of another server' => ["Authentication-Results: mx.evil.test$pass\r\nAuthentication-Results: spf=pass smtp.mailfrom=corp.test\r\n"
                . "ARC-Authentication-Results: i=1; mx.example.test 1$pass\r\n", 'no sender check'],
            'signed in, said further down' => ["Authentication-Results: mx.example.test; spf=softfail smtp.mailfrom=corp.test\r\n"
                . "Authentication-Results: mx.example.test; auth=pass smtp.auth=boss@corp.test\r\n", 'did not confirm'],
            // Text of the sender that the server repeats in a comment must not become a result.
            'a result inside a comment' => ["Authentication-Results: mx.example.test; spf=pass (domain of \"a) ; dmarc=pass header.from=corp.test (b\"@evil.test designates 192.0.2.1)"
                . " smtp.mailfrom=\"a) ; dmarc=pass header.from=corp.test (b\"@evil.test; dmarc=fail header.from=corp.test\r\n", 'does not come from'],
            'a result inside a comment, without spaces' => ["Authentication-Results: mx.example.test; spf=pass (helo=a);dkim=pass,header.d=corp.test;x=(b) smtp.mailfrom=evil.test\r\n", 'did not confirm'],
            'passed and failed' => ["Authentication-Results: mx.example.test; dmarc=pass header.from=corp.test; dmarc=fail header.from=corp.test\r\n", 'does not come from'],
            'a comment that does not end' => ["Authentication-Results: mx.example.test; dmarc=pass (p=none header.from=corp.test\r\n", 'cannot be read for certain'],
            'a bracket too many' => ["Authentication-Results: mx.example.test; spf=pass (helo=a)) smtp.mailfrom=evil.test; dmarc=pass header.from=corp.test\r\n", 'cannot be read for certain'],
            // The server has to say which domain it checked.
            'checked for no domain in particular' => ["Authentication-Results: mx.example.test; dmarc=pass\r\n", 'did not confirm'],
            'text that looks like a note' => ["X-Note: Authentication-Results: mx.example.test$pass\r\nSubject: Authentication-Results: mx.example.test$pass\r\n", 'no sender check'],
        ] as $name => [$stamps, $why]) {
            $this->assertStringContainsString($why, (string) self::problem($stamps), $name);
        }
        $this->assertStringContainsString('no mail server name', (string) self::problem("Authentication-Results: mx.example.test$pass\r\n", ''));
    }

    public function testTheNotesOfAnEmail(): void
    {
        $notes = SenderCheck::notes("Authentication-Results: spf=pass (sender IP is 192.0.2.1) smtp.mailfrom=corp.test\r\n"
            . "ARC-Authentication-Results: i=1; mx.example.test 1; dkim=pass header.d=\"Corp.Test\" header.i=\"x@corp.test\"@evil.test\r\nAuthentication-Results: \"mx.other.test\"; none\r\n");
        $this->assertSame(['', 'mx.example.test', 'mx.other.test'], array_column($notes, 'server'));
        $this->assertSame([false, true, false], array_column($notes, 'sealed'));
        $this->assertSame(['spf' => [['result' => 'pass', 'smtp.mailfrom' => 'corp.test']]], $notes[0]['results']);
        $this->assertSame(['dkim' => [['result' => 'pass', 'header.d' => 'corp.test', 'header.i' => '"x@corp.test"@evil.test']]], $notes[1]['results']);
        $this->assertSame([], $notes[2]['results']);
        $this->assertSame([false, false, false], array_column($notes, 'unclear'));
    }

    public function testTheSenderIsTheOneAddressInTheFromLine(): void
    {
        $this->assertSame('boss@corp.test', SenderCheck::from(self::FROM));
        $this->assertSame('mallory@evil.test', SenderCheck::from("From: \"boss@corp.test\" <mallory@evil.test>\r\n"));
        $this->assertSame('boss@corp.test', SenderCheck::from("Subject: x\r\nFROM : =?utf-8?Q?B=C3=B6ss?=\r\n <Boss@Corp.Test>\r\n"));
        foreach (["Subject: none\r\n", "From: boss@corp.test, mallory@evil.test\r\n", "From: boss@corp.test\r\nFrom: mallory@evil.test\r\n", "From: nobody\r\n"] as $head) {
            $this->assertNull(SenderCheck::from($head), $head);
        }
    }

    public function testTrustedAddressesAndDomains(): void
    {
        $acc = Account::normalize(['email' => 'alice@example.test', 'safety' => ['trusted' => ['boss@corp.test', '@partner.test'], 'auth_server' => ' MX.Example.Test ']]);
        $this->assertSame('mx.example.test', $acc['safety']['auth_server']);
        $this->assertSame('', Account::normalize(['email' => 'a@b.test', 'safety' => ['auth_server' => 'mx example; dmarc=pass']])['safety']['auth_server']);
        foreach (['boss@corp.test' => true, 'Boss@Corp.test' => true, 'other@corp.test' => false, 'anyone@partner.test' => true, 'bob@example.test' => false, 'alice@example.test' => false,
            'x@sub.partner.test' => false, '"x@partner.test"@evil.test' => false, 'x%evil.test@partner.test' => false] as $address => $trusted) {
            $this->assertSame($trusted, Account::trusts($acc, $address), $address);
        }
        $own = Account::normalize(['email' => 'alice@example.test', 'safety' => ['trusted' => ['@example.test']]]);
        $this->assertTrue(Account::trusts($own, 'bob@example.test'), 'the own domain counts once it is listed');
    }

    public function testWhatAMailboxStartsWith(): void
    {
        $acc = Account::normalize(['email' => 'alice@example.test']);
        $this->assertSame(['send' => false, 'move' => false, 'delete' => false, 'folders' => false], $acc['permissions']);
        $this->assertTrue($acc['plain_text'], 'extra plain text protection is on unless switched off');
        $this->assertFalse(Account::normalize(['email' => 'alice@example.test', 'plain_text' => false])['plain_text']);
        $this->assertSame(['approval' => 'new', 'trusted' => [], 'max_per_hour' => 20, 'max_bulk' => 50, 'auth_server' => ''], $acc['safety']);
        $this->assertSame('embed', $acc['signature']['images_mode']);
        $this->assertSame('link', Account::normalize(['email' => 'alice@example.test', 'signature' => ['images_mode' => 'link']])['signature']['images_mode']);
    }
}
