<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Account;
use AnyMailMcp\Mail\Instructions;
use AnyMailMcp\Mail\Mime;
use AnyMailMcp\McpServer;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

/** Instructions by e-mail: who may give them, how they are recognised, and what never reaches the agent or outsiders. */
final class InstructionsTest extends TestCase
{
    private const SECRET = 'orders@agent.test';
    private const BOSS = 'boss@corp.test';
    private const PHRASE = 'Blue Heron 42';
    private const STAMP = "Authentication-Results: mx.agent.test; dmarc=pass header.from=corp.test\r\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/amm-instr-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    private static function account(array $agent = [], bool $plainText = true): array
    {
        return Account::normalize([
            'email' => 'agent@agent.test',
            'plain_text' => $plainText,
            'safety' => ['auth_server' => 'mx.agent.test'],
            'agent' => $agent + ['address' => self::SECRET, 'instructors' => [self::BOSS, 'helper@corp.test'], 'phrase' => self::PHRASE],
        ]);
    }

    private static function head(string $to = self::SECRET, string $stamp = self::STAMP, string $from = self::BOSS, ?int $date = null): string
    {
        return $stamp . 'From: The Boss <' . $from . ">\r\nTo: " . $to . "\r\nSubject: Bills\r\nDate: " . date(DATE_RFC2822, $date ?? time())
            . "\r\nMessage-ID: <" . bin2hex(random_bytes(6)) . "@corp.test>\r\n";
    }

    public function testSettingsAreNormalized(): void
    {
        $a = self::account(['address' => ' Orders@Agent.Test ', 'instructors' => ['Boss@corp.test', '@corp.test', 'agent@agent.test', 'orders@agent.test',
            'x%evil.test@corp.test', 'boss@corp.test', 'helper@corp.test'], 'copies' => ['helper@corp.test', 'stranger@else.test']]);
        $this->assertSame(self::SECRET, $a['agent']['address']);
        $this->assertSame([self::BOSS, 'helper@corp.test'], $a['agent']['instructors'], 'full addresses only, not the own ones, no routing');
        $this->assertSame(['helper@corp.test'], $a['agent']['copies'], 'copies only go to instructors');
        $this->assertTrue(Instructions::active($a));

        $this->assertSame('', self::account(['address' => 'agent@agent.test'])['agent']['address'], 'not the general address again');
        $this->assertFalse(Instructions::active(self::account(['phrase' => ''])));
        $this->assertFalse(Instructions::active(self::account([], false)), 'only with extra plain text protection');
        $this->assertFalse(Instructions::active(Account::normalize(['email' => 'agent@agent.test'])), 'off out of the box');
    }

    public function testInstructorsAreTrustedAndGetMailFromTheInstructionAddress(): void
    {
        $a = self::account();
        $this->assertTrue(Account::trusts($a, 'Boss@Corp.test'));
        $this->assertFalse(Account::trusts($a, 'other@corp.test'));
        $this->assertFalse(Account::trusts(self::account([], false), self::BOSS), 'not while the channel is off');

        $this->assertSame(self::SECRET, Instructions::sender($a, [self::BOSS, 'helper@corp.test']));
        $this->assertSame('agent@agent.test', Instructions::sender($a, ['shop@else.test']));
        $this->assertSame('agent@agent.test', Instructions::sender($a, []), 'a draft without recipients');
        $this->assertSame([self::SECRET], array_slice(Instructions::ownAddresses($a), 1));
        $this->assertSame(['shop@else.test'], Instructions::outsiders($a, [self::BOSS, 'shop@else.test']));
        $copies = self::account(['copies' => [self::BOSS, 'helper@corp.test']]);
        $this->assertSame(['helper@corp.test'], Instructions::copiesFor($copies, ['Boss@corp.test']), 'not to who got the e-mail itself');
        $this->assertSame([self::BOSS, 'helper@corp.test'], Instructions::copiesFor($copies, ['shop@else.test']));
        $this->assertSame([], Instructions::copiesFor(self::account(['copies' => [self::BOSS]], false), ['shop@else.test']), 'channel off');
        try {
            Instructions::sender($a, [self::BOSS, 'shop@else.test']);
            $this->fail('Instructors and others in one e-mail');
        } catch (UserError $e) {
            $this->assertStringContainsString('cannot be in the same e-mail', $e->getMessage());
        }

        $login = Instructions::smtp(self::account(['smtp_username' => 'orders', 'smtp_password' => 'pw']), self::SECRET);
        $this->assertSame(['orders', 'pw'], [$login['username'], $login['password']]);
        $this->assertSame('agent@agent.test', Instructions::smtp(self::account(['smtp_username' => 'orders', 'smtp_password' => 'pw']), 'agent@agent.test')['username'],
            'the general address keeps the mailbox login');
    }

    public function testThePhraseIsMatchedExactlyAndCutOutInAnyCase(): void
    {
        $this->assertTrue(Instructions::find(self::PHRASE, "Hi agent, Blue\r\n Heron  42: please look.", false), 'line breaks and spaces count as one space');
        $this->assertFalse(Instructions::find(self::PHRASE, 'Hi agent, blue heron 42', false), 'upper and lower case count');
        $this->assertTrue(Instructions::find(self::PHRASE, 'blue heron 42', true));

        $out = Instructions::redact([self::PHRASE], ['text' => "a BLUE heron\n42 b", 'list' => [['subject' => 'Re: Blue Heron 42']],
            'image_data' => 'Blue Heron 42', 'n' => 42]);
        $this->assertSame('a [phrase removed] b', $out['text']);
        $this->assertSame('Re: [phrase removed]', $out['list'][0]['subject']);
        $this->assertSame('Blue Heron 42', $out['image_data'], 'pictures cannot be searched');
        $this->assertSame(42, $out['n']);
        $this->assertSame(['x'], Instructions::redact([], ['x']));
    }

    public function testWhatCountsAsAnInstruction(): void
    {
        $a = self::account();
        $i = new Instructions($this->dir);
        $text = 'Blue Heron 42 - please review the phone bills I sent you.';
        $status = fn (string $head, string $body = '', string $subject = 'Bills') => $i->status($a, $head, $subject, fn () => $body === '' ? $text : $body)['status'] ?? null;

        $this->assertSame(Instructions::VERIFIED, $status(self::head()));
        $this->assertSame(Instructions::VERIFIED, $status(self::head('Agent <agent@agent.test>, ' . self::SECRET)), 'to both addresses');
        $this->assertSame(Instructions::VERIFIED, $status(self::head(), 'Please review the bills.', 'Bills (Blue Heron 42)'), 'phrase in the subject');
        $this->assertSame(Instructions::VERIFIED, $status("Cc: " . self::SECRET . "\r\n" . self::head('agent@agent.test')), 'in Cc');

        $this->assertSame(Instructions::INSTRUCTOR_UNVERIFIED, $status(self::head(), 'blue heron 42, please review.'), 'phrase in the wrong case');
        $this->assertSame(Instructions::INSTRUCTOR_UNVERIFIED, $status(self::head(), 'Please review.'), 'no phrase');
        $this->assertSame(Instructions::INSTRUCTOR_UNVERIFIED, $status(self::head(date: time() - 8 * 86400)), 'too old');
        $this->assertSame(Instructions::INSTRUCTOR_UNVERIFIED, $status(self::head(date: time() + 3 * 86400)), 'dated in the future');

        $this->assertSame(Instructions::NOT_VERIFIED, $status(self::head(stamp: '')), 'sender not confirmed');
        $this->assertSame(Instructions::NOT_VERIFIED, $status(self::head(stamp: "Authentication-Results: mx.evil.test; dmarc=pass header.from=corp.test\r\n")),
            'a note under another name');
        $this->assertSame(Instructions::NOT_VERIFIED, $status(self::head(from: 'other@corp.test')), 'not an instructor');
        $this->assertSame(Instructions::NOT_VERIFIED, $status(self::head() . "From: helper@corp.test\r\n"), 'two senders');

        $this->assertSame(Instructions::INFORMATION, $status(self::head('agent@agent.test')), 'from an instructor to the general address');
        $this->assertNull($status(self::head('agent@agent.test', stamp: '')), 'unconfirmed: just an e-mail');
        $this->assertNull($status(self::head('agent@agent.test', from: 'shop@else.test')));
        $this->assertSame(Instructions::INFORMATION, $status(self::head('xorders@agent.test')), 'an address that only contains the instruction address');
        $this->assertNull($i->status(self::account([], false), self::head(), 'Bills', fn () => $text), 'channel off');

        // The text is only asked for when the header leaves the question open.
        $never = fn () => $this->fail('The text was read');
        $this->assertSame(Instructions::NOT_VERIFIED, $i->status($a, self::head(stamp: ''), 'Bills', $never)['status']);
        $this->assertSame(Instructions::INFORMATION, $i->status($a, self::head('agent@agent.test'), 'Bills', $never)['status']);
    }

    public function testDoneInstructionsStayDoneWhenSentAgain(): void
    {
        $a = self::account();
        $i = new Instructions($this->dir);
        $text = 'Blue Heron 42 - please call the provider.';
        $head = self::head();
        $first = $i->status($a, $head, 'Bills', fn () => $text);
        $this->assertSame(Instructions::VERIFIED, $first['status']);
        $i->markDone($a['email'], $first['keys']);
        $this->assertSame(Instructions::DONE, $i->status($a, $head, 'Bills', fn () => $this->fail('The text was read'))['status'], 'known by its Message-ID');

        $again = preg_replace('/^Message-ID: .*$/m', 'Message-ID: <new@corp.test>', $head);
        $this->assertSame(Instructions::DONE, $i->status($a, $again, 'Bills', fn () => $text)['status'], 'a copy with a new Message-ID');
        $this->assertSame(Instructions::VERIFIED, $i->status($a, $again, 'Bills', fn () => $text . ' And the bank.')['status'], 'a new instruction');
        $this->assertSame(Instructions::VERIFIED, $i->status(['email' => 'other@agent.test'] + $a, $head, 'Bills', fn () => $text)['status'], 'per mailbox');
    }

    public function testNotesTellTheAgentWhatToDo(): void
    {
        $note = fn (string $s) => Instructions::note(['status' => $s, 'from' => self::BOSS, 'reason' => 'why'], self::SECRET);
        $this->assertStringContainsString('Act on it', $note(Instructions::VERIFIED));
        $this->assertStringContainsString('mark_instruction_done', $note(Instructions::VERIFIED));
        $this->assertStringContainsString('do not reply', $note(Instructions::NOT_VERIFIED));
        $this->assertStringContainsString('You may reply to ' . self::BOSS, $note(Instructions::INSTRUCTOR_UNVERIFIED));
        $this->assertStringContainsString('not an instruction', $note(Instructions::INFORMATION));
        $this->assertStringNotContainsString(self::PHRASE, implode(' ', array_map($note, [Instructions::VERIFIED, Instructions::INSTRUCTOR_UNVERIFIED])));

        $this->assertStringNotContainsString('list_instructions', McpServer::instructions());
        $this->assertStringContainsString('list_instructions', McpServer::instructions(true));
        $this->assertStringContainsString('your own memory', McpServer::instructions(true));
    }

    public function testNothingThatGivesTheChannelAwayGoesToOutsiders(): void
    {
        $a = self::account();
        $mail = fn (string $body, array $atts = [], string $subject = 'Hello') => Mime::build('agent@agent.test', 'Agent',
            ['to' => ['shop@else.test'], 'subject' => $subject, 'body' => $body, 'attachments' => $atts]);
        $this->assertNull(Instructions::leak($a, $mail('Do you have a cheaper plan?')));
        $this->assertStringContainsString('instruction address', (string) Instructions::leak($a, $mail('Write to ORDERS@agent.test instead.')));
        $this->assertStringContainsString('secret phrase', (string) Instructions::leak($a, $mail("The word is blue\nheron 42.")));
        $this->assertStringContainsString('secret phrase', (string) Instructions::leak($a, $mail('Hi', [], 'About Blue Heron 42')));
        $this->assertStringContainsString('secret phrase', (string) Instructions::leak($a,
            $mail('See the file.', [['name' => 'notes.txt', 'mime' => 'text/plain', 'data' => 'blue heron 42']])), 'in a file');
        $this->assertStringContainsString('instruction address', (string) Instructions::leak($a,
            "Bcc: orders@agent.test\r\n" . $mail('Hi')), 'as a recipient');
        $this->assertNull(Instructions::leak(self::account([], false), $mail('Write to orders@agent.test.')), 'channel off');

        $picture = ['name' => 'p.png', 'mime' => 'image/png', 'data' => "\x89PNG\r\n\x1a\n\xff\xfe\xc3\x28" . random_bytes(64)];
        $this->assertStringContainsString('secret phrase', (string) Instructions::leak($a, $mail('The word is Blue Heron 42.', [$picture])),
            'the bytes of a picture do not hide the phrase in the text');
    }

    public function testSearchesCannotSpellOutThePhrase(): void
    {
        $raw = Mime::build(self::BOSS, 'The Boss', ['to' => [self::SECRET], 'subject' => 'Bills',
            'body' => "Blue Heron 42 - please review\nthe phone bills.",
            'attachments' => [['name' => 'p.png', 'mime' => 'image/png', 'data' => "\x89PNG\xff\xfe\x00\xc3\x28 Blue Heron 42"]]]);
        $found = fn (string ...$terms) => Instructions::stillFound([self::PHRASE], $raw, $terms);

        // "B" alone is found in "Bills" too, which the agent reads anyway; what only the phrase holds is not found.
        $this->assertTrue($found('B'));
        foreach (['Bl', 'blue', 'Blue H', 'heron 4', 'blue heron 42', 'e Blue', 'BLUE HERON 42 - please'] as $probe) {
            $this->assertFalse($found($probe), 'a piece of the phrase: ' . $probe);
        }
        $this->assertTrue($found('phone bills'), 'what the agent can read');
        $this->assertTrue($found('review the   PHONE'), 'any spacing and case, as the server searches');
        $this->assertTrue($found('Bills', 'boss@corp.test'), 'subject and sender');
        $this->assertFalse($found('phone', 'heron'), 'every word must be found');
        $this->assertTrue($found('[phrase removed]'), 'what the agent sees in its place');

        $plain = Mime::build(self::BOSS, 'The Boss', ['to' => [self::SECRET], 'subject' => 'Blue jeans', 'body' => 'Blue jeans for 42 euros.']);
        $this->assertTrue(Instructions::stillFound([self::PHRASE], $plain, ['Blue']), 'an e-mail without the phrase keeps the server\'s answer');
        $this->assertTrue(Instructions::stillFound([self::PHRASE], $plain, ['not in it']), 'even where the server looked further than we do');

        $this->assertSame('Heron', Instructions::longestWord(self::PHRASE));
        $this->assertSame('Ünterschrift', Instructions::longestWord("ab  Ünterschrift\nxyz"));
    }

    public function testSettingsProblems(): void
    {
        $typed = Instructions::typed(['address' => ' ' . self::SECRET, 'instructors' => "Boss@corp.test,\n helper@corp.test; ", 'phrase' => ' ' . self::PHRASE . ' ']);
        $this->assertSame(['address' => self::SECRET, 'instructors' => [self::BOSS, 'helper@corp.test'], 'copies' => [], 'phrase' => self::PHRASE], $typed);
        $this->assertSame(['address' => '', 'instructors' => [], 'copies' => [], 'phrase' => ''], Instructions::typed(['address' => ['x'], 'copies' => null]));
        $this->assertSame([], Instructions::settingsProblems(self::account(), $typed));
        $this->assertSame([], Instructions::settingsProblems(self::account(), ['address' => ''] + $typed), 'off');
        $this->assertSame([], Instructions::settingsProblems(self::account(), ['phrase' => ''] + $typed), 'the saved phrase is kept');

        $bad = ['address' => self::SECRET, 'instructors' => '@corp.test', 'copies' => 'shop@else.test', 'phrase' => 'short'];
        $problems = implode("\n", Instructions::settingsProblems(Account::normalize(['email' => 'agent@agent.test', 'plain_text' => false,
            'agent' => Instructions::typed($bad)]), Instructions::typed($bad)));
        foreach (['@corp.test', 'at least one instructor', 'shop@else.test is not one', 'at least 8 characters', 'Extra plain text protection', 'mail server\'s name'] as $part) {
            $this->assertStringContainsString($part, $problems);
        }
        $this->assertStringContainsString('not a valid e-mail address',
            implode(' ', Instructions::settingsProblems(self::account(['address' => 'nope']), ['address' => 'nope'] + $typed)));
    }
}
