<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Approvals;
use AnyMailMcp\Config;
use AnyMailMcp\FileStore;
use Throwable;

/**
 * Safety rules that the AI cannot get around, because the server applies them:
 *  - e-mails to recipients this mailbox never wrote to wait for a person's approval (or every e-mail, or none – per mailbox),
 *  - more than N e-mails per hour wait for approval,
 *  - moving or deleting many messages at once, and permanent deletion, wait for approval.
 * "Known" recipients: the mailbox's own domain, the trusted list, addresses it sent to before (remembered, or found in Sent).
 */
final class SendGuard
{
    public const MODES = ['new', 'always', 'never'];

    /** Public mail providers: sharing one of these domains does not make someone a colleague. */
    private const PUBLIC_DOMAINS = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'yahoo.com', 'ymail.com',
        'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com', 'pm.me', 'mail.com', 'zoho.com',
        'fastmail.com', 'hey.com', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'gmx.com', 'web.de', 't-online.de',
        'freenet.de', 'posteo.de', 'mailbox.org', 'bluewin.ch', 'hispeed.ch', 'orange.fr', 'free.fr', 'laposte.net',
        'libero.it', 'yandex.ru', 'yandex.com', 'mail.ru', 'qq.com', '163.com', '126.com', 'naver.com',
    ];

    /** account => timestamp of the hourly-limit slot this request reserved in check() */
    private array $reserved = [];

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
     * Why an e-mail needs approval, or null if it may go out now.
     * @return array{reason: ?string, new: list<string>}
     */
    public function check(array $acc, array $recipients): array
    {
        $s = $acc['safety'];
        $email = $acc['email'];
        $known = $this->known->read()['known'][$email] ?? [];
        $new = [];
        if ($s['approval'] !== 'never') {
            $inSent = []; // address => found in the Sent folder
            foreach ($recipients as $r) {
                $address = strtolower(trim($r));
                if (isset($known[$address]) || $this->isTrusted($acc, $address)) {
                    continue;
                }
                $inSent[$address] ??= $this->sentBefore($acc, $address);
                if (!$inSent[$address]) {
                    $new[] = $r;
                }
            }
            if ($found = array_keys(array_filter($inSent))) {
                $this->known->transaction(function (array &$d) use ($email, $found): void {
                    foreach ($found as $address) {
                        $d['known'][$email][$address] = time();
                    }
                });
            }
        }
        $reason = match (true) {
            $s['approval'] === 'always' => 'Every e-mail from this mailbox needs approval.',
            $new !== [] && $s['approval'] === 'new' => 'First e-mail to ' . implode(', ', $new) . '.',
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

    /** Puts an e-mail into the approval queue; returns the tool result for the AI. */
    public function holdMessage(array $acc, string $stored, array $recipients, array $new, string $reason, ?array $draft): array
    {
        $summary = self::summarize($stored);
        $id = $this->queue($acc, 'send', $reason, ['summary' => $summary,
            // Base64: a stored draft may be 8-bit text in another charset, which JSON cannot hold.
            'message_base64' => base64_encode($stored), 'recipients' => array_values($recipients), 'new_recipients' => $new, 'draft' => $draft]);
        return $this->pending($acc, $id, $reason) + ['to' => $summary['to'], 'subject' => $summary['subject']];
    }

    /** Puts a tool call (bulk move, bulk or permanent delete) into the approval queue. */
    public function holdTool(array $acc, string $tool, array $args, string $reason, string $description): array
    {
        $id = $this->queue($acc, 'tool', $reason, ['tool' => $tool, 'args' => $args, 'summary' => ['description' => $description]]);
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
     * Same domain as the mailbox, or on its trusted list. $address is lowercase.
     * A domain only counts for a plain address: routing in the part before the @ ("x%evil.com@",
     * "evil.com!x@", "\"x@evil.com\"@") can make the mail server pass the e-mail on to another domain.
     */
    private function isTrusted(array $acc, string $address): bool
    {
        if (substr_count($address, '@') !== 1 || strpbrk($address, '%!"\\') !== false) {
            return false;
        }
        $domain = Mime::domain($address);
        if ($domain !== '' && $domain === Mime::domain($acc['email']) && !in_array($domain, self::PUBLIC_DOMAINS, true)) {
            return true; // colleagues on the same (company) domain
        }
        foreach ($acc['safety']['trusted'] as $t) {
            if ($t === $address || ltrim($t, '@') === $domain) {
                return true;
            }
        }
        return false;
    }

    /**
     * Looks in the Sent folder for an earlier e-mail from this mailbox to this exact address (To or Cc).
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
                        || strcasecmp((string) $m->from()?->email(), $acc['email']) !== 0) {
                        continue;
                    }
                    $h = Mime::parseHeaders($im->rawHeader($m));
                    $list = Mime::decodeHeader(($h['to'] ?? '') . ',' . ($h['cc'] ?? ''));
                    if (preg_match('/(^|[\s<,;"])' . preg_quote($address, '/') . '($|[\s>,;"])/i', $list)) {
                        return true;
                    }
                }
            }
        } catch (Throwable) {
            // unknown is the safe answer
        }
        return false;
    }

    /** What a person needs to see before approving: recipients, subject, the text, attachments. */
    public static function summarize(string $raw): array
    {
        $out = ['to' => [], 'cc' => [], 'bcc' => [], 'subject' => '', 'text' => '', 'warnings' => [], 'attachments' => []];
        try {
            $m = \ZBateson\MailMimeParser\Message::from($raw, false);
            foreach (['to', 'cc', 'bcc'] as $k) {
                $h = $m->getHeader($k);
                $out[$k] = $h instanceof \ZBateson\MailMimeParser\Header\AddressHeader
                    ? array_map(fn ($a) => $a->getEmail(), $h->getAddresses()) : [];
            }
            $out['subject'] = (string) $m->getSubject();
            $text = (string) $m->getTextContent();
            $html = (string) $m->getHtmlContent();
            // Show what the recipient will see, and warn if the e-mail carries text they won't see (a way to smuggle data out).
            $v = Visible::body($text, $html);
            $out['text'] = mb_substr($v['text'], 0, 20000);
            $out['warnings'] = $v['warnings'];
            foreach ($m->getAllAttachmentParts() as $p) {
                $out['attachments'][] = ['name' => (string) ($p->getFilename() ?? 'attachment'), 'size' => strlen((string) $p->getContent())];
            }
        } catch (Throwable) {
            $out['text'] = '(preview not available)';
        }
        return $out;
    }
}
