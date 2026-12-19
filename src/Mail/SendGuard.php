<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Account;
use AnyMailMcp\Approvals;
use AnyMailMcp\Config;
use AnyMailMcp\FileStore;
use Throwable;

/**
 * Safety rules that the AI cannot get around, because the server applies them:
 *  - e-mails to recipients this mailbox never wrote to wait for a person's approval (or every e-mail, or none – per mailbox),
 *  - more than N e-mails per hour wait for approval,
 *  - moving or deleting more than N messages within an hour, and permanent deletion, wait for approval,
 *  - in a mailbox that acts on instructions only (see Instructions), e-mails to others than instructors wait unless they carry
 *    out an open instruction and go to its people or trusted addresses; so do moves and deletions without an instruction.
 * "Known" recipients: the trusted list, addresses it sent to before (remembered, or found in Sent).
 */
final class SendGuard
{
    public const MODES = ['new', 'always', 'never'];

    /** Characters of an e-mail shown for approval at most; more is announced in a warning. */
    private const MAX_PREVIEW = 200_000;
    /** More formatting (layout attributes of the HTML) than this is unusual for an e-mail written here. */
    private const MUCH_FORMATTING = 2000;

    /** account => timestamp of the hourly-limit slot this request reserved in check() */
    private array $reserved = [];
    /** account => [timestamp, number of messages] that the last reserveBulk() counted */
    private array $bulk = [];
    /** The UID the tool call at hand names as its instruction (see instructedBy()). */
    private ?int $named = null;
    /** The open instruction found there (MailService::instruction()), null if there is none; false until it is looked up. */
    private array|false|null $instruction = false;

    private readonly FileStore $known;

    /** @param array{id: ?string, name: ?string, app: ?string} $who the person and app asking */
    public function __construct(
        private readonly Config $cfg,
        private readonly MailService $mail,
        private readonly array $who,
        private readonly string $baseUrl,
    ) {
        $this->known = new FileStore($cfg->dataDir . '/known.php');
    }

    /**
     * The instruction the tool call at hand carries out, for a mailbox that acts on instructions only: its UID in INBOX as the
     * agent gave it, or null. Set for every call, so that none goes by the instruction of the one before.
     */
    public function instructedBy(?int $uid): void
    {
        $this->named = $uid;
        $this->instruction = false;
    }

    /**
     * Why an action of a mailbox that acts on instructions only needs approval, or null. With $recipients, an e-mail: one to
     * instructors only needs no instruction, and one that carries out an instruction may go to its people and trusted addresses.
     * @param ?list<string> $recipients lower case; null for moving or deleting
     */
    public function uninstructed(array $acc, ?array $recipients): ?string
    {
        if (!Instructions::instructedOnly($acc)) {
            return null;
        }
        $outsiders = Instructions::outsiders($acc, $recipients ?? []);
        if ($recipients !== null && $outsiders === []) {
            return null;
        }
        // Looked up only now: most e-mails of an agent go to its instructors, and the look-up reads the e-mail.
        if ($this->instruction === false) {
            $this->instruction = $this->named === null ? null : $this->mail->instruction($acc, $this->named);
        }
        $instruction = $this->instruction;
        if ($instruction === null) {
            $what = $recipients === null ? 'this' : 'this e-mail';
            return $this->named === null
                ? 'No instruction asks for ' . $what . ', and this mailbox acts on instructions only.'
                : 'Message ' . $this->named . ' in INBOX is no open verified instruction, so nothing asks for ' . $what . '.';
        }
        $others = array_filter($outsiders, fn ($r) => !Account::trusts($acc, $r) && !in_array($r, $instruction['people'], true));
        if ($others !== []) { // the people of the e-mail it answers take a search, so they are asked for last
            $others = array_diff($others, $instruction['answered']());
        }
        return $others === [] ? null : 'The instruction "' . $instruction['subject'] . '" (message ' . $this->named
            . ') does not name ' . implode(', ', $others) . ', and this mailbox acts on instructions only.';
    }

    /**
     * Why an e-mail needs approval, or null if it may go out now.
     * @param list<string> $recipients lower case, without duplicates
     * @return array{reason: ?string, new: list<string>}
     */
    public function check(array $acc, array $recipients): array
    {
        $s = $acc['safety'];
        $email = $acc['email'];
        $known = $this->known->read()['known'][$email] ?? [];
        $new = [];
        if ($s['approval'] !== 'never') {
            $found = []; // address => now, for those found in the Sent folder
            foreach ($recipients as $r) {
                if (isset($known[$r]) || Account::trusts($acc, $r)) {
                    continue;
                }
                if ($this->sentBefore($acc, $r)) {
                    $found[$r] = time();
                } else {
                    $new[] = $r;
                }
            }
            if ($found !== []) {
                $this->known->transaction(function (array &$d) use ($email, $found): void {
                    $d['known'][$email] = $found + ($d['known'][$email] ?? []);
                });
            }
        }
        $reason = match (true) {
            ($why = $this->uninstructed($acc, $recipients)) !== null => $why,
            $s['approval'] === 'always' => 'Every e-mail from this mailbox needs approval.',
            $new !== [] => 'First e-mail to ' . implode(', ', $new) . '.',
            !$this->reserveSlot($email, $s['max_per_hour']) => 'More than ' . $s['max_per_hour'] . ' e-mails in the last hour from this mailbox.',
            default => null,
        };
        return ['reason' => $reason, 'new' => $new];
    }

    /**
     * Counts this e-mail against the hourly limit in the same locked step that checks it, so parallel
     * requests cannot all pass on the old count. False if the limit is reached.
     */
    private function reserveSlot(string $account, int $max): bool
    {
        $now = time();
        $ok = $this->known->transaction(function (array &$d) use ($account, $max, $now): bool {
            $d['sent'][$account] = array_values(array_filter($d['sent'][$account] ?? [], fn ($t) => $t > $now - 3600));
            if (count($d['sent'][$account]) >= $max) {
                return false;
            }
            $d['sent'][$account][] = $now;
            return true;
        });
        if ($ok) {
            $this->reserved[$account] = $now;
        }
        return $ok;
    }

    /** Gives back the slot check() reserved, when the e-mail was certainly not sent. */
    public function release(string $account): void
    {
        $t = $this->reserved[$account] ?? null;
        unset($this->reserved[$account]);
        if ($t === null) {
            return;
        }
        $this->known->transaction(function (array &$d) use ($account, $t): void {
            $i = array_search($t, $d['sent'][$account] ?? [], true);
            if ($i !== false) {
                array_splice($d['sent'][$account], $i, 1);
            }
        });
    }

    /**
     * Counts messages about to be moved or deleted against the hourly limit, in the same locked step that checks it
     * (many small steps add up like one large one). False if they would go over the limit; nothing is counted then.
     */
    public function reserveBulk(string $account, int $messages, int $max): bool
    {
        $now = time();
        unset($this->bulk[$account]);
        $ok = $this->known->transaction(function (array &$d) use ($account, $messages, $max, $now): bool {
            $d['bulk'][$account] = array_values(array_filter($d['bulk'][$account] ?? [], fn ($x) => $x[0] > $now - 3600));
            if (array_sum(array_column($d['bulk'][$account], 1)) + $messages > $max) {
                return false;
            }
            $d['bulk'][$account][] = [$now, $messages];
            return true;
        });
        if ($ok) {
            $this->bulk[$account] = [$now, $messages];
        }
        return $ok;
    }

    /** Gives back what the last reserveBulk() counted, when nothing was moved or deleted after all. */
    public function releaseBulk(string $account): void
    {
        $mine = $this->bulk[$account] ?? null;
        unset($this->bulk[$account]);
        if ($mine === null) {
            return;
        }
        $this->known->transaction(function (array &$d) use ($account, $mine): void {
            $i = array_search($mine, $d['bulk'][$account] ?? [], true);
            if ($i !== false) {
                array_splice($d['bulk'][$account], $i, 1);
            }
        });
    }

    /** Puts an e-mail into the approval queue; returns the tool result for the AI. */
    public function holdMessage(array $acc, string $stored, array $recipients, array $new, string $reason, ?array $draft): array
    {
        Memory::raise(strlen($stored) * 8 + 64_000_000); // parsed, encoded and stored: several copies at once
        $summary = self::summarize($stored, self::signatures($acc));
        $id = $this->queue($acc, 'send', $reason, ['summary' => $summary,
            // Base64: a stored draft may be 8-bit text in another charset, which JSON cannot hold.
            'message_base64' => base64_encode($stored), 'recipients' => array_values($recipients), 'new_recipients' => $new, 'draft' => $draft]);
        return $this->pending($acc, $id, $reason) + ['to' => $summary['to'], 'subject' => $summary['subject']];
    }

    /**
     * Puts a tool call (bulk move, bulk or permanent delete) into the approval queue.
     * @param list<array{from: string, subject: string, date: string}> $messages the messages it is about, for the person who decides
     * @param array<int, string> $fingerprints of these messages by UID (see Imap::fingerprints): what is approved is these messages,
     *        not whatever has their folder name and numbers later
     */
    public function holdTool(array $acc, string $tool, array $args, string $reason, string $description, array $messages, array $fingerprints): array
    {
        $id = $this->queue($acc, 'tool', $reason, ['tool' => $tool, 'args' => $args, 'fingerprints' => $fingerprints,
            'summary' => ['description' => $description, 'messages' => $messages]]);
        return $this->pending($acc, $id, $reason);
    }

    /** Adds an approval item with who asked for it; returns its id. */
    private function queue(array $acc, string $kind, string $reason, array $fields): string
    {
        return (new Approvals($this->cfg->dataDir))->add([
            'user' => (string) ($this->who['id'] ?? ''), 'user_name' => $this->who['name'] ?? null, 'app' => $this->who['app'] ?? 'App',
            'account' => $acc['email'], 'kind' => $kind, 'reason' => $reason,
        ] + $fields);
    }

    private function pending(array $acc, string $id, string $reason): array
    {
        $url = $this->baseUrl . '/admin/approvals#a-' . $id;
        return [
            'account' => $acc['email'], 'sent' => false, 'pending_approval' => true, 'reason' => $reason, 'approval_url' => $url,
            'note' => 'Not done yet: a safety rule of this mailbox requires a person to approve this. Tell the user to open ' . $url
                . ' and approve it there. Do not try to achieve the same in another way (other recipients, other tools, splitting it up).',
        ];
    }

    /** Remembers successful sends: the recipients become known, and the hourly count goes up. */
    public function recordSent(string $account, array $recipients): void
    {
        $reserved = isset($this->reserved[$account]);
        unset($this->reserved[$account]);
        $this->known->transaction(function (array &$d) use ($account, $recipients, $reserved): void {
            foreach ($recipients as $r) {
                $d['known'][$account][strtolower($r)] = time();
            }
            $d['sent'][$account] = array_values(array_filter($d['sent'][$account] ?? [], fn ($t) => $t > time() - 3600));
            if (!$reserved) {
                $d['sent'][$account][] = time(); // e.g. approved e-mails, which were not counted in check()
            }
            if (count($d['known'][$account]) > 20000) {
                arsort($d['known'][$account]);
                $d['known'][$account] = array_slice($d['known'][$account], 0, 20000, true);
            }
        });
    }

    /**
     * Looks in the Sent folder for an earlier e-mail from this mailbox (either of its addresses) to this exact address (To or Cc).
     * Drafts and other people's messages there do not count: they may have been put there, not sent.
     */
    private function sentBefore(array $acc, string $address): bool
    {
        try {
            $im = $this->mail->imap($acc);
            $sent = $im->specialFolder('sent');
            if ($sent === null) {
                return false;
            }
            foreach (['to', 'cc'] as $field) {
                $uids = array_slice($im->search($sent, [$field => $address]), 0, 3);
                foreach ($im->fetchMany($sent, $uids, false) as $m) {
                    if (Imap::hasFlag($m, '\\draft')
                        || !Instructions::isOwn($acc, (string) $m->from()?->email())) {
                        continue;
                    }
                    $sentTo = array_merge(Mime::headerAddresses($m->header('to')), Mime::headerAddresses($m->header('cc')));
                    if (in_array($address, array_map('strtolower', $sentTo), true)) {
                        return true;
                    }
                }
            }
        } catch (Throwable) {
            // unknown is the safe answer
        }
        return false;
    }

    /**
     * The mailbox's signatures, each as it reads in the plain-text version of an e-mail and in its visible text. They are set
     * up by a person and may differ between the two, which is no reason for a warning.
     * @return list<array{0: string, 1: string}>
     */
    private static function signatures(array $acc): array
    {
        $out = [];
        foreach (array_merge([$acc['signature'] ?? []], $acc['signature']['variants'] ?? []) as $s) {
            $text = $s['text'] ?? null;
            $html = $s['html'] ?? null;
            if ($text !== null || $html !== null) {
                $out[] = [$text ?? Signature::plainText((string) $html), $html !== null ? Visible::fromHtml($html)[0] : $text];
            }
        }
        return $out;
    }

    /**
     * What a person needs to see before approving: recipients, subject, the text, attachments, and everything else that
     * is sent along without being visible to the reader, since that is a way to smuggle data out.
     * @param list<array{0: string, 1: string}> $signatures of the mailbox, see signatures()
     * @return array{to: list<string>, cc: list<string>, bcc: list<string>, subject: string, text: string, warnings: list<string>,
     *     attachments: list<array>, links: list<string>, unseen: string, plain: string, formatting: string}
     */
    public static function summarize(string $raw, array $signatures = []): array
    {
        $out = ['to' => [], 'cc' => [], 'bcc' => [], 'subject' => '', 'text' => '', 'warnings' => [], 'attachments' => [],
            'links' => [], 'unseen' => '', 'plain' => '', 'formatting' => ''];
        try {
            $m = \ZBateson\MailMimeParser\Message::from($raw, false);
            foreach (['to', 'cc', 'bcc'] as $k) {
                $out[$k] = Mime::headerAddresses($m->getHeader($k));
            }
            $invisible = 0;
            $out['subject'] = Visible::cleanAll((string) $m->getSubject(), $invisible);
            $body = BodyText::ofMessage($m);
            $removed = [];
            $v = Visible::body($body['text'], $body['html'], $removed);
            $invisible += $v['invisible'];
            // Visible::body words these for someone reading an e-mail ("was removed"); here nothing is removed, so it is shown instead.
            $warnings = array_values(array_filter($v['warnings'], fn ($w) => preg_match('/invisible (text|characters) were removed|plain-text version/', $w) !== 1));
            $unseen = [];
            $formatting = '';
            if ($body['html'] !== '') {
                $u = Unseen::inHtml($body['html'], $v['text'] . "\n" . implode("\n", $removed));
                $out['links'] = $u['links'];
                $unseen = array_values(array_unique(array_merge($u['hidden'], $removed)));
                $formatting = implode("\n", $u['formatting']);
                if (strlen($formatting) > self::MUCH_FORMATTING) {
                    $warnings[] = 'This e-mail has an unusual amount of formatting (' . number_format(strlen($formatting)) . ' characters of layout attributes). They are listed below under "Formatting".';
                }
                if (!$u['complete']) {
                    $warnings[] = 'The HTML of this e-mail could not be checked completely for content that is not shown.';
                }
                $invisible += Visible::cleanText($body['text'] . implode('', $unseen) . $formatting . implode('', $u['links']))[1];
                if ($body['text'] !== '' && Unseen::textDiffers($body['text'], $v['text'], $u['links'], $signatures)) {
                    $out['plain'] = Visible::cleanText($body['text'])[0];
                    $warnings[] = 'The plain-text version of this e-mail differs from the text shown first. Some mail programs show that version; it is shown below.';
                }
            }
            if ($invisible > 0) {
                $warnings[] = 'This e-mail contains ' . $invisible . ' invisible characters (zero-width or hidden Unicode characters). They can carry hidden data and are not shown here.';
            }
            $count = array_sum(array_map('mb_strlen', $unseen));
            if ($count >= 20) {
                $warnings[] = number_format($count) . ' characters are sent along that the reader does not see. They are listed below under "Not visible to the reader".';
            }
            foreach (['text' => $v['text'], 'unseen' => implode("\n", $unseen), 'plain' => $out['plain'], 'links' => implode("\n", $out['links']), 'formatting' => $formatting] as $k => $s) {
                $more = mb_strlen($s) - self::MAX_PREVIEW;
                if ($more > 0) {
                    $warnings[] = 'This e-mail is longer than what is shown here: ' . number_format($more) . ' more characters follow at the end'
                        . ['text' => '', 'unseen' => ' of what is not visible', 'plain' => ' of the plain-text version', 'links' => ' of the link addresses', 'formatting' => ' of the formatting'][$k] . '.';
                }
                $s = mb_substr($s, 0, self::MAX_PREVIEW);
                $out[$k] = $k === 'links' ? ($s === '' ? [] : explode("\n", $s)) : $s;
            }
            $out['warnings'] = $warnings;
            foreach ($m->getAllAttachmentParts() as $p) {
                $out['attachments'][] = ['name' => (string) ($p->getFilename() ?? 'attachment'), 'size' => strlen((string) $p->getContent())];
            }
        } catch (Throwable) {
            $out['text'] = '(preview not available)';
            $out['warnings'][] = 'This e-mail could not be read for the preview. Do not send it unless you know what it contains.';
        }
        return $out;
    }
}
