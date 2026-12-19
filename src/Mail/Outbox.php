<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Account;
use AnyMailMcp\I18n;
use AnyMailMcp\UserError;
use Throwable;

/**
 * Composing, sending, drafts, replies and forwards. Sent copies go to the Sent folder unless the provider files them itself.
 * Mailboxes that take instructions by e-mail write to instructors from the instruction address, and send the chosen instructors a
 * copy of every e-mail (see Instructions).
 */
final class Outbox
{
    /** @param ?SendGuard $guard safety rules; null only when a person already approved (see Approvals) */
    public function __construct(private readonly MailService $mail, private readonly Signature $signature, private readonly ?SendGuard $guard = null)
    {
    }

    /**
     * Normalizes compose arguments into a compose array (see Mime::build).
     * @param array $args to, cc, bcc, subject, body, html, signature, attachments
     */
    public function compose(array $acc, array $args, bool $requireTo = true): array
    {
        $html = Unseen::strip((string) ($args['html'] ?? '')); // comments and the like are not for the reader, so they are not sent
        $c = [
            'to' => Mime::addressList($args['to'] ?? null, 'to'),
            'cc' => Mime::addressList($args['cc'] ?? null, 'cc'),
            'bcc' => Mime::addressList($args['bcc'] ?? null, 'bcc'),
            'subject' => (string) ($args['subject'] ?? ''),
            'body' => (string) ($args['body'] ?? ''),
            'html' => trim($html) !== '' ? $html : null,
            'attachments' => $this->resolveAttachments($acc, $args['attachments'] ?? []),
        ];
        if ($requireTo && $c['to'] === []) {
            throw new UserError('At least one recipient (to) is required');
        }
        if ($c['body'] === '' && $c['html'] === null) {
            throw new UserError('body (or html) is required');
        }
        if ($acc['plain_text'] && $c['html'] !== null) {
            // The mailbox sends text only. HTML alone becomes text, with the link addresses written out.
            if ($c['body'] !== '') {
                $c['note'] = 'This mailbox sends plain text only: the HTML version was left out.';
            } elseif (($c['body'] = Signature::plainText($c['html'])) !== '') {
                $c['note'] = 'This mailbox sends plain text only: the HTML was turned into text.';
            } else {
                throw new UserError('This mailbox sends plain text only, and the HTML contains no text. Give the message as body.');
            }
            $c['html'] = null;
        }
        if ($c['body'] === '') {
            $c['body'] = Mime::htmlToText((string) $c['html']); // before a signature or quote is added to it
        }
        if (($args['signature'] ?? false) === true) { // only when asked for
            $c = $this->signature->apply($acc, $c);
        }
        return $c;
    }

    public function sendMessage(array $acc, array $c): array
    {
        Account::requirePermission($acc, 'send');
        if ($c['to'] === []) {
            throw new UserError('At least one recipient (to) is required');
        }
        $msg = $this->build($acc, $c);
        return $this->deliver($acc, $msg, array_merge($c['to'], $c['cc'], $c['bcc']))
            + ['attachments' => self::attachmentSummary($c['attachments'])] + self::note($c);
    }

    private static function note(array $c): array
    {
        $notes = array_filter([$c['note'] ?? null, Mime::unconfirmed($c)
            ? 'Attachments were passed on unread from an e-mail whose sender is not confirmed: they stay closed in this e-mail too.' : null]);
        return $notes === [] ? [] : ['content_note' => implode(' ', $notes)];
    }

    public function saveDraft(array $acc, array $c, ?int $replaceUid = null): array
    {
        $im = $this->mail->imap($acc);
        $drafts = $im->requireSpecial('drafts');
        $problem = null;
        if ($replaceUid !== null) {
            try {
                $old = $im->fetch($drafts, $replaceUid, false);
                if (Imap::hasFlag($old, '\\draft')) {
                    $h = Imap::headers($old); // a new version of a reply must stay in its conversation
                    $c['in_reply_to'] ??= Mime::messageIds($h['in-reply-to'] ?? '')[0] ?? null;
                    $c['references'] ??= array_slice(Mime::messageIds($h['references'] ?? ''), -30);
                } else {
                    $problem = 'message ' . $replaceUid . ' in ' . $drafts . ' is not a draft';
                }
            } catch (Throwable $e) {
                $problem = $e->getMessage();
            }
        }
        $msg = $this->build($acc, $c);
        $uid = $im->append($drafts, $msg, ['\\Draft', '\\Seen']);
        $out = ['saved_as_draft' => true, 'account' => $acc['email'], 'folder' => $drafts, 'uid' => $uid,
            'to' => $c['to'], 'subject' => $c['subject'], 'attachments' => self::attachmentSummary($c['attachments'])] + self::note($c);
        if ($replaceUid !== null) {
            try {
                if ($problem !== null) {
                    throw new UserError($problem);
                }
                $im->expunge($drafts, [$replaceUid]);
                $out['replaced_draft_removed'] = true;
            } catch (Throwable $e) {
                $out['replaced_draft_removed'] = false;
                $out['warning'] = 'New draft saved, but the old draft could not be removed: ' . $e->getMessage();
            }
        }
        return $out;
    }

    /** Sends a stored draft unchanged (except Date/Message-ID), then removes it from Drafts. */
    public function sendDraft(array $acc, ?string $folder, int $uid): array
    {
        Account::requirePermission($acc, 'send');
        $im = $this->mail->imap($acc);
        $drafts = $im->requireSpecial('drafts');
        // Only drafts: pointed at received mail, this would resend someone else's message.
        if ($folder !== null && strcasecmp($folder, $drafts) !== 0) {
            throw new UserError('send_draft only sends from the drafts folder (' . $drafts . ')');
        }
        $m = $im->raw($drafts, $uid);
        $raw = (string) $m;
        // Only a message marked as a draft is removed after sending.
        $removable = Imap::hasFlag($m, '\\draft');
        [$head, $body] = array_pad(preg_split('/\r?\n\r?\n/', $raw, 2), 2, '');
        $lines = Mime::headerLines(rtrim($head));
        // Addresses as a MIME parser reads them (like the approval page), so that text in a quoted
        // display name ("x@evil.test" <y@corp.test>) is never taken for an address.
        $parsed = \ZBateson\MailMimeParser\Message::from($head . "\r\n\r\n", false);
        $emails = fn (string $k) => Mime::addressList(Mime::headerAddresses($parsed->getHeader($k)), $k);
        $from = $emails('from');
        if (count($from) !== 1 || !Instructions::isOwn($acc, $from[0])) {
            throw new UserError('Draft sender (' . (implode(', ', $from) ?: 'none') . ') does not match this account');
        }
        $rcpt = array_merge($emails('to'), $emails('cc'), $emails('bcc'));
        if ($rcpt === []) {
            throw new UserError('Draft has no recipients');
        }
        if (strcasecmp($from[0], $expected = Instructions::sender($acc, $rcpt)) !== 0) {
            throw new UserError('This draft is from ' . $from[0] . ', but an e-mail to these recipients goes out from ' . $expected
                . ' (e-mails to instructors from the instruction address, to everyone else from the general address). Save it again with save_draft (replace_uid ' . $uid . ').');
        }
        // A draft with text or files of the instruction channel that got its recipients in a mail program.
        if (Instructions::internal($acc, $head) && ($outsiders = Instructions::outsiders($acc, $rcpt)) !== []) {
            throw new UserError('This draft carries text or files of an e-mail to the instruction address, which only instructors may see, and '
                . implode(', ', $outsiders) . ' is none. Write a new e-mail with only what they need to know.');
        }
        if ($acc['plain_text'] && \ZBateson\MailMimeParser\Message::from($raw, false)->getHtmlPartCount() > 0) {
            throw new UserError('This mailbox sends plain text only, and this draft has an HTML version. '
                . 'Write it again as text with save_draft (replace_uid ' . $uid . '), or the user sends it from their mail program.');
        }
        $stored = [];
        $hasId = false;
        $skip = ['date', 'x-uniform-type-identifier', 'x-apple-mail-remote-attachments', 'x-apple-base-url',
            'x-apple-windows-friendly', 'x-apple-auto-saved', 'x-apple-mail-plain-text-draft'];
        foreach ($lines as $l) {
            $name = strtolower(trim((string) strstr($l, ':', true)));
            if (in_array($name, $skip, true)) {
                continue;
            }
            $hasId = $hasId || $name === 'message-id';
            $stored[] = $l;
        }
        $add = ['Date: ' . date(DATE_RFC2822)];
        if (!$hasId) {
            $add[] = 'Message-ID: ' . Mime::messageId($acc['email']);
        }
        $body = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $body);
        $message = implode("\r\n", array_merge($stored, $add)) . "\r\n\r\n" . $body;
        $r = $this->deliver($acc, $message, $rcpt, $removable ? ['folder' => $drafts, 'uid' => $uid] : null);
        if ($r['sent'] === true && !$removable) {
            $r['draft_removed'] = false;
            $r['note'] = 'The message was kept in ' . $drafts . ' because it is not marked as a draft.';
        } elseif ($r['sent'] === true) {
            try {
                $im->expunge($drafts, [$uid]);
                $r['draft_removed'] = true;
            } catch (Throwable) {
                $r['draft_removed'] = false;
            }
        }
        return $r;
    }

    /**
     * Reply or forward. Returns the compose array; the caller sends it or saves it as a draft.
     * @param array $args uid, folder, body, html, to, cc, bcc, reply_all, quote_original, include_attachments, signature, attachments
     */
    public function composeRelated(array $acc, string $folder, int $uid, array $args, bool $forward): array
    {
        $im = $this->mail->imap($acc);
        $m = $im->fetch($folder, $uid);
        $h = Imap::headers($m);
        $lang = $acc['language'];
        $subject = (string) $m->subject();
        $prefix = I18n::t($lang, $forward ? 'forward.prefix' : 'reply.prefix');
        $already = $forward ? '/^\s*(fwd?|wg|tr)\s*:/i' : '/^\s*(re|aw|sv|antw)\s*:/i';
        $phrases = $this->mail->phrases();
        $subject = Instructions::redact($phrases, $subject); // instructors type it anew each time; it is never passed on
        $args['subject'] = (preg_match($already, $subject) ? '' : $prefix) . $subject;
        $emails = fn (array $list) => array_values(array_filter(array_map(fn ($x) => (string) $x->email(), $list),
            fn (string $e) => !Instructions::isOwn($acc, $e)));

        if (!$forward && !isset($args['to'])) {
            $to = $emails(array_filter([$m->replyTo() ?? $m->from()]));
            if ($to === []) {
                $to = $emails($m->to());
            }
            $args['to'] = $to;
            if (!empty($args['reply_all']) && !isset($args['cc'])) {
                $exclude = array_map('strtolower', $to); // the mailbox's own addresses are left out by $emails already
                $args['cc'] = array_values(array_unique(array_filter(
                    array_merge($emails($m->to()), $emails($m->cc())),
                    fn ($e) => !in_array(strtolower($e), $exclude, true),
                )));
            }
        }
        if (!$forward && empty($args['to'])) {
            throw new UserError('No reply recipient found; specify to explicitly');
        }
        if (($args['body'] ?? '') === '' && ($args['html'] ?? '') === '') {
            if (!$forward) {
                throw new UserError('body is required');
            }
            $args['body'] = ' ';
        }
        $c = $this->compose($acc, $args);
        // What is written on the instruction channel stays between the instructors and the agent.
        $c['instruction_source'] = Instructions::internal($acc, $m->head());

        if (!$forward) {
            $ids = Mime::messageIds($h['message-id'] ?? '');
            if (count($ids) === 1) {
                $c['in_reply_to'] = $ids[0];
                $refs = Mime::messageIds($h['references'] ?? $h['in-reply-to'] ?? '');
                $c['references'] = array_slice(array_values(array_unique(array_merge($refs, $ids))), -30);
            }
        }
        if ($forward || !empty($args['quote_original'])) {
            $b = $im->body($m);
            if ($b['skipped'] > 0) {
                $c['note'] = trim(($c['note'] ?? '') . ' ' . MailService::skippedNote($b['skipped']));
            }
            // Forward/quote what the reader saw, not hidden parts. Without an HTML version, link addresses go into the text.
            $text = Instructions::redact($phrases, Visible::body($b['text'], $b['html'], links: $acc['plain_text'])['text']);
            $head = I18n::t($lang, 'quote.header') . "\n" . I18n::t($lang, 'quote.from') . ': ' . Imap::fmt($m->from())
                . "\n" . I18n::t($lang, 'quote.date') . ': ' . ($h['date'] ?? '') . "\n" . I18n::t($lang, 'quote.subject') . ': ' . $subject;
            $c['body'] = rtrim($c['body']) . "\n\n" . $head . "\n\n" . $text;
            if ($c['html'] !== null) {
                $orig = $b['html'] !== '' ? Instructions::redact($phrases, Unseen::strip(preg_replace('~^.*<body[^>]*>|</body>.*$~is', '', $b['html']) ?? '')) : Mime::textToHtml($text);
                $c['html'] .= '<br><br><div>' . Mime::textToHtml($head) . '</div>'
                    . '<blockquote style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">' . $orig . '</blockquote>';
            }
            if ($forward && ($args['include_attachments'] ?? true) !== false) {
                $orig = [];
                foreach ($b['attachments'] as $meta) {
                    $p = $this->mail->file($acc, $folder, $m, $meta['section'], Mime::MAX_ATTACHMENT_BYTES);
                    $orig[] = ['name' => Mime::safeFilename($p['name'])] + $p;
                }
                $c['attachments'] = array_merge($orig, $c['attachments']);
                Mime::checkBudget($c['attachments']);
            }
        }
        return $c;
    }

    /**
     * The raw message for a compose array. Every e-mail written here passes through, so a text-only mailbox gets no HTML,
     * files that are passed on unread are remembered (see MailService::rememberPassedOn()), and the sender is the address
     * these recipients get e-mails from (see Instructions::sender()).
     */
    private function build(array $acc, array $c): string
    {
        if ($acc['plain_text']) {
            $c = ['html' => null, 'inline' => []] + $c;
        }
        $recipients = array_merge($c['to'], $c['cc'], $c['bcc']);
        $outsiders = Instructions::outsiders($acc, $recipients);
        // From an e-mail of the instruction channel: quoted or forwarded (composeRelated()), or one of its files (MailService::file()).
        // The e-mail written here is marked as one too, so that it is not the way around: as a draft it may have no recipients yet.
        $c['channel'] = ($c['instruction_source'] ?? false) || in_array(true, array_column($c['attachments'], 'instruction'), true);
        if ($c['channel'] && $outsiders !== []) {
            throw new UserError('This e-mail passes on text or files of an e-mail to the instruction address, which only instructors may see, to '
                . implode(', ', $outsiders) . '. Write a new e-mail with only what they need to know.');
        }
        $from = Instructions::sender($acc, $recipients);
        $this->mail->rememberPassedOn(array_column(array_filter($c['attachments'], fn ($a) => $a['unconfirmed'] ?? false), 'data'));
        return Mime::withBcc(Mime::build($from, $acc['name'], $c), $c['bcc']);
    }

    /**
     * Sends now, or – if a safety rule says so – puts the e-mail into the approval queue (see SendGuard).
     * $message is the Sent copy (includes Bcc); $draft is removed after sending.
     */
    private function deliver(array $acc, string $message, array $recipients, ?array $draft = null): array
    {
        $recipients = array_values(array_unique(array_map('strtolower', $recipients)));
        if (($leak = Instructions::leak($this->mail->channels(), $recipients, $message)) !== null) {
            throw new UserError($leak);
        }
        if ($this->guard !== null) {
            $check = $this->guard->check($acc, $recipients);
            if ($check['reason'] !== null) {
                return $this->guard->holdMessage($acc, $message, $recipients, $check['new'], $check['reason'], $draft);
            }
        }
        $r = $this->transmit($acc, $message, $recipients);
        if ($r['sent'] === false) {
            $this->guard?->release($acc['email']); // certainly not sent: it does not count against the hourly limit
        }
        return $r;
    }

    /** Sends an e-mail a person approved, exactly as it was shown to them. */
    public function sendApproved(array $acc, array $item, ?SendGuard $record = null): array
    {
        Account::requirePermission($acc, 'send'); // it may have been switched off while the e-mail waited
        $message = isset($item['message_base64']) ? (string) base64_decode((string) $item['message_base64'], true) : (string) ($item['message'] ?? '');
        $r = $this->transmit($acc, $message, $item['recipients']);
        if ($r['sent'] === true) {
            $record?->recordSent($acc['email'], $item['recipients']);
            if (is_array($item['draft'] ?? null)) {
                try {
                    $this->mail->imap($acc)->expunge((string) $item['draft']['folder'], [(int) $item['draft']['uid']]);
                } catch (Throwable) {
                    $r['warning'] = 'Sent, but the draft could not be removed from Drafts.';
                }
            }
        }
        return $r;
    }

    /** Why a tool result is a failed send, or null (sent, waiting for approval, or not a send at all). */
    public static function failure(array $r): ?string
    {
        if (($r['pending_approval'] ?? false) === true || !array_key_exists('sent', $r) || $r['sent'] === true) {
            return null;
        }
        return (string) ($r['error'] ?? 'not sent');
    }

    /**
     * SMTP delivery plus copy to Sent, and the instructors' copies (see sendCopies()). The Bcc header is only in the Sent copy,
     * never in what is sent.
     */
    private function transmit(array $acc, string $message, array $recipients): array
    {
        $from = SenderCheck::from(self::head($message));
        $from = $from !== null && Instructions::isOwn($acc, $from) ? $from : $acc['email'];
        $wire = Mime::withoutBcc($message);
        $r = Smtp::send(Instructions::smtp($acc, $from), $from, $recipients, $wire);
        $r = ['account' => $acc['email']] + ($from !== $acc['email'] ? ['sent_from' => $from] : []) + $r;
        if ($r['sent'] !== true) {
            return $r;
        }
        $this->guard?->recordSent($acc['email'], $recipients);
        $r += $this->sendCopies($acc, $wire, $from, $recipients);
        if (!$acc['save_sent']) {
            return $r + ['saved_to_sent' => 'by_provider'];
        }
        try {
            $im = $this->mail->imap($acc);
            $sent = $im->requireSpecial('sent');
            $im->append($sent, $message, ['\\Seen']);
            $r += ['saved_to_sent' => true, 'sent_folder' => $sent];
        } catch (Throwable $e) {
            $r += ['saved_to_sent' => false, 'warning' => 'The message was sent, but saving a copy to Sent failed. Do not resend.',
                'sent_copy_error' => $e->getMessage()];
        }
        return $r;
    }

    /**
     * Sends the instructors chosen for copies (who did not get the e-mail itself) a copy of an e-mail that went out: a new e-mail
     * from the instruction address with the original attached as it was sent, so a reply reaches nobody else. Copies do not count
     * against the hourly limit and are not filed in Sent.
     * @param string $sent the e-mail as it was sent (without Bcc), $sender the address it went out from
     */
    private function sendCopies(array $acc, string $sent, string $sender, array $recipients): array
    {
        $to = Instructions::copiesFor($acc, $recipients);
        if ($to === []) {
            return [];
        }
        $from = $acc['agent']['address'];
        $lang = $acc['language'];
        $subject = trim((string) preg_replace('/\s+/u', ' ', Mime::decodeHeader(Mime::parseHeaders(self::head($sent))['subject'] ?? '')));
        $body = sprintf(I18n::t($lang, 'copy.body'), $sender, implode(', ', $recipients), date(DATE_RFC2822));
        $c = ['to' => $to, 'cc' => [], 'bcc' => [], 'subject' => I18n::t($lang, 'copy.prefix') . $subject, 'body' => $body, 'html' => null,
            'attachments' => [['name' => Mime::safeFilename(($subject !== '' ? $subject : 'e-mail') . '.eml'), 'mime' => 'message/rfc822', 'data' => $sent]]];
        try {
            $raw = Mime::build($from, $acc['name'], $c);
        } catch (UserError) { // too large to attach
            $c['attachments'] = [];
            $c['body'] .= "\n\n" . I18n::t($lang, 'copy.too_large');
            $raw = Mime::build($from, $acc['name'], $c);
        }
        $r = Smtp::send(Instructions::smtp($acc, $from), $from, $to, $raw);
        return $r['sent'] === true ? ['copy_sent_to' => $to]
            : ['copy_warning' => 'The e-mail was sent, but the copy to ' . implode(', ', $to) . ' was not: ' . ($r['error'] ?? 'unknown error') . '. Do not resend the e-mail.'];
    }

    /** The header block of a raw message, without copying the rest (which may be megabytes of attachments). */
    private static function head(string $message): string
    {
        return substr($message, 0, preg_match('/\r?\n\r?\n/', $message, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($message));
    }

    private function resolveAttachments(array $acc, mixed $list): array
    {
        if ($list === null || $list === []) {
            return [];
        }
        if (!is_array($list) || !array_is_list($list)) {
            throw new UserError('attachments must be an array');
        }
        if (count($list) > Mime::MAX_ATTACHMENTS) {
            throw new UserError('Too many attachments (max ' . Mime::MAX_ATTACHMENTS . ')');
        }
        $out = [];
        $fetched = []; // messages files are taken from, so that each is fetched only once
        foreach ($list as $i => $att) {
            $label = 'attachments[' . $i . ']';
            if (!is_array($att)) {
                throw new UserError($label . ' must be an object');
            }
            $name = is_string($att['filename'] ?? null) && $att['filename'] !== '' ? $att['filename'] : null;
            $mime = null;
            $unconfirmed = false; // a file taken from an e-mail that has its attachments closed is passed on unread
            $instruction = false; // a file taken from an e-mail to the instruction address (see MailService::file())
            if (isset($att['content_base64'])) {
                $data = base64_decode(preg_replace('/\s+/', '', (string) $att['content_base64']) ?? '', true);
                if ($data === false) {
                    throw new UserError($label . '.content_base64 is not valid base64');
                }
            } elseif (isset($att['content_text'])) {
                $data = (string) $att['content_text'];
            } elseif (isset($att['uid'], $att['section'])) {
                $src = isset($att['account']) ? $this->mail->account((string) $att['account']) : $acc;
                $im = $this->mail->imap($src);
                $folder = (string) ($att['folder'] ?? 'INBOX');
                $m = $fetched[$src['email']][$folder][(int) $att['uid']] ??= $im->fetch($folder, (int) $att['uid']);
                $p = $this->mail->file($src, $folder, $m, (string) $att['section'], Mime::MAX_ATTACHMENT_BYTES);
                $ending = fn (string $file) => strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if ($src['plain_text'] && $name !== null && $ending($name) !== $ending($p['name'])) {
                    // The ending decides how a file is read: an HTML page named .txt would be given with its hidden parts.
                    throw new UserError($label . '.filename must keep the ending of ' . $p['name'] . ' in this mailbox');
                }
                $unconfirmed = $p['unconfirmed'];
                $instruction = $p['instruction'];
                $data = $p['data'];
                $name ??= $p['name'];
                $mime = $p['mime'];
            } else {
                throw new UserError($label . ' needs content_text, content_base64, or uid + section');
            }
            if ($name === null) {
                throw new UserError($label . '.filename is required');
            }
            $name = Mime::safeFilename($name);
            if (isset($att['mime_type'])) {
                if (!preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', (string) $att['mime_type'])) {
                    throw new UserError($label . '.mime_type is invalid');
                }
                $mime = strtolower((string) $att['mime_type']);
            }
            $mime ??= Mime::guessMime($name, $data);
            if (str_starts_with($mime, 'text/') && !str_contains($mime, ';') && mb_check_encoding($data, 'UTF-8')) {
                $mime .= '; charset=UTF-8';
            }
            $out[] = ['name' => $name, 'mime' => $mime, 'data' => $data, 'unconfirmed' => $unconfirmed, 'instruction' => $instruction];
        }
        Mime::checkBudget($out);
        return $out;
    }

    private static function attachmentSummary(array $atts): array
    {
        return array_map(fn ($x) => ['filename' => $x['name'], 'mime_type' => $x['mime'], 'size_bytes' => strlen($x['data'])], $atts);
    }
}
