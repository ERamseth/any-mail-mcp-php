<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Account;
use AnyMailMcp\I18n;
use AnyMailMcp\UserError;
use Throwable;

/** Composing, sending, drafts, replies and forwards. Sent copies go to the Sent folder unless the provider files them itself. */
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
        $c = [
            'to' => Mime::addressList($args['to'] ?? null, 'to'),
            'cc' => Mime::addressList($args['cc'] ?? null, 'cc'),
            'bcc' => Mime::addressList($args['bcc'] ?? null, 'bcc'),
            'subject' => (string) ($args['subject'] ?? ''),
            'body' => (string) ($args['body'] ?? ''),
            'html' => isset($args['html']) && $args['html'] !== '' ? (string) $args['html'] : null,
            'attachments' => $this->resolveAttachments($acc, $args['attachments'] ?? []),
        ];
        if ($requireTo && $c['to'] === []) {
            throw new UserError('At least one recipient (to) is required');
        }
        if ($c['body'] === '' && $c['html'] === null) {
            throw new UserError('body (or html) is required');
        }
        if (($args['signature'] ?? true) !== false) {
            $c = $this->signature->apply($acc, $c);
        }
        return $c;
    }

    public function sendMessage(array $acc, array $c): array
    {
        Account::requirePermission($acc, 'send', 'Sending');
        if ($c['to'] === []) {
            throw new UserError('At least one recipient (to) is required');
        }
        $msg = Mime::build($acc['email'], $acc['name'], $c);
        return $this->deliver($acc, $msg, array_merge($c['to'], $c['cc'], $c['bcc']), Mime::withBcc($msg, $c['bcc']))
            + ['attachments' => self::attachmentSummary($c['attachments'])];
    }

    public function saveDraft(array $acc, array $c, ?int $replaceUid = null): array
    {
        $im = $this->mail->imap($acc);
        $drafts = $im->requireSpecial('drafts');
        $msg = Mime::withBcc(Mime::build($acc['email'], $acc['name'], $c), $c['bcc']);
        $uid = $im->append($drafts, $msg, ['\\Draft', '\\Seen']);
        $out = ['saved_as_draft' => true, 'account' => $acc['email'], 'folder' => $drafts, 'uid' => $uid,
            'to' => $c['to'], 'subject' => $c['subject'], 'attachments' => self::attachmentSummary($c['attachments'])];
        if ($replaceUid !== null) {
            try {
                if (!$im->isDraft($drafts, $replaceUid)) {
                    throw new UserError('message ' . $replaceUid . ' in ' . $drafts . ' is not a draft');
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
        Account::requirePermission($acc, 'send', 'Sending');
        $im = $this->mail->imap($acc);
        $drafts = $im->requireSpecial('drafts');
        $folder ??= $drafts;
        $raw = $im->raw($folder, $uid);
        // Only a real draft is removed after sending; any other message it was pointed at stays where it is.
        $removable = strcasecmp($folder, $drafts) === 0 && $im->isDraft($folder, $uid);
        [$head, $body] = array_pad(preg_split('/\r?\n\r?\n/', $raw, 2), 2, '');
        $lines = preg_split('/\r?\n(?![ \t])/', rtrim($head)) ?: [];
        $h = Mime::parseHeaders($head);
        $from = Mime::addressList(self::addrs($h['from'] ?? ''), 'from');
        if ($from === [] || strcasecmp($from[0], $acc['email']) !== 0) {
            throw new UserError('Draft sender (' . ($from[0] ?? 'none') . ') does not match this account');
        }
        $rcpt = [];
        foreach (['to', 'cc', 'bcc'] as $k) {
            $rcpt = array_merge($rcpt, Mime::addressList(self::addrs(Mime::decodeHeader($h[$k] ?? '')), $k));
        }
        $rcpt = array_values(array_unique($rcpt));
        if ($rcpt === []) {
            throw new UserError('Draft has no recipients');
        }
        $wire = [];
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
            if ($name !== 'bcc') {
                $wire[] = $l;
            }
        }
        $add = ['Date: ' . date(DATE_RFC2822)];
        if (!$hasId) {
            $add[] = 'Message-ID: ' . Mime::messageId($acc['email']);
        }
        $body = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $body);
        $r = $this->deliver($acc, implode("\r\n", array_merge($wire, $add)) . "\r\n\r\n" . $body, $rcpt,
            implode("\r\n", array_merge($stored, $add)) . "\r\n\r\n" . $body, $removable ? ['folder' => $folder, 'uid' => $uid] : null);
        if ($r['sent'] === true && !$removable) {
            $r['draft_removed'] = false;
            $r['note'] = 'The message was kept in ' . $folder . ' because it is not a draft in the Drafts folder.';
        } elseif ($r['sent'] === true) {
            try {
                $im->expunge($folder, [$uid]);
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
        $h = Mime::parseHeaders($im->rawHeader($m));
        $lang = $acc['language'];
        $subject = (string) $m->subject();
        $prefix = I18n::t($lang, $forward ? 'forward.prefix' : 'reply.prefix');
        $already = $forward ? '/^\s*(fwd?|wg|tr)\s*:/i' : '/^\s*(re|aw|sv|antw)\s*:/i';
        $args['subject'] = (preg_match($already, $subject) ? '' : $prefix) . $subject;
        $self = strtolower($acc['email']);
        $notSelf = fn (string $e) => strtolower($e) !== $self;
        $emails = fn (array $list) => array_values(array_filter(array_map(fn ($x) => (string) $x->email(), $list), $notSelf));

        if (!$forward && !isset($args['to'])) {
            $to = $emails(array_filter([$m->replyTo() ?? $m->from()]));
            if ($to === []) {
                $to = $emails($m->to());
            }
            $args['to'] = $to;
            if (!empty($args['reply_all']) && !isset($args['cc'])) {
                $exclude = array_map('strtolower', array_merge($to, [$self]));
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
            $text = Visible::body($b['text'], $b['html'])['text']; // forward/quote what the reader saw, not hidden parts
            $head = I18n::t($lang, 'quote.header') . "\n" . I18n::t($lang, 'quote.from') . ': ' . Imap::fmt($m->from())
                . "\n" . I18n::t($lang, 'quote.date') . ': ' . ($h['date'] ?? '') . "\n" . I18n::t($lang, 'quote.subject') . ': ' . $subject;
            $c['body'] = rtrim($c['body']) . "\n\n" . $head . "\n\n" . $text;
            if ($c['html'] !== null) {
                $orig = $b['html'] !== '' ? (preg_replace('~^.*<body[^>]*>|</body>.*$~is', '', $b['html']) ?? '') : Mime::textToHtml($text);
                $c['html'] .= '<br><br><div>' . Mime::textToHtml($head) . '</div>'
                    . '<blockquote style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">' . $orig . '</blockquote>';
            }
            if ($forward && ($args['include_attachments'] ?? true) !== false) {
                $orig = [];
                foreach ($b['attachments'] as $meta) {
                    $p = $im->partOf($folder, $m, $meta['section'], Mime::MAX_ATTACHMENT_BYTES);
                    $orig[] = ['name' => Mime::safeFilename($p['name']), 'mime' => $p['mime'], 'data' => $p['data']];
                }
                $c['attachments'] = array_merge($orig, $c['attachments']);
                Mime::checkBudget($c['attachments']);
            }
        }
        return $c;
    }

    /**
     * Sends now, or – if a safety rule says so – puts the e-mail into the approval queue (see SendGuard).
     * $stored is the Sent copy (includes Bcc); $draft is removed after sending.
     */
    private function deliver(array $acc, string $wire, array $recipients, string $stored, ?array $draft = null): array
    {
        $recipients = array_values(array_unique(array_map('strtolower', $recipients)));
        if ($this->guard !== null) {
            $check = $this->guard->check($acc, $recipients);
            if ($check['reason'] !== null) {
                return $this->guard->holdMessage($acc, $stored, $recipients, $check['new'], $check['reason'], $draft);
            }
        }
        $r = $this->transmit($acc, $wire, $recipients, $stored);
        if ($r['sent'] === false) {
            $this->guard?->release($acc['email']); // certainly not sent: it does not count against the hourly limit
        }
        return $r;
    }

    /** Sends an e-mail a person approved, exactly as it was shown to them. */
    public function sendApproved(array $acc, array $item, ?SendGuard $record = null): array
    {
        Account::requirePermission($acc, 'send', 'Sending'); // it may have been switched off while the e-mail waited
        $r = $this->transmit($acc, Mime::withoutBcc($item['message']), $item['recipients'], $item['message']);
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

    /** SMTP delivery plus copy to Sent. */
    private function transmit(array $acc, string $wire, array $recipients, string $stored): array
    {
        $r = Smtp::send($acc['smtp'], $acc['email'], array_values(array_unique($recipients)), $wire);
        $r = ['account' => $acc['email']] + $r;
        if ($r['sent'] !== true) {
            return $r;
        }
        $this->guard?->recordSent($acc['email'], $recipients);
        if (!$acc['save_sent']) {
            return $r + ['saved_to_sent' => 'by_provider'];
        }
        try {
            $im = $this->mail->imap($acc);
            $sent = $im->requireSpecial('sent');
            $im->append($sent, $stored, ['\\Seen']);
            $r += ['saved_to_sent' => true, 'sent_folder' => $sent];
        } catch (Throwable $e) {
            $r += ['saved_to_sent' => false, 'warning' => 'The message was sent, but saving a copy to Sent failed. Do not resend.',
                'sent_copy_error' => $e->getMessage()];
        }
        return $r;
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
        foreach ($list as $i => $att) {
            $label = 'attachments[' . $i . ']';
            if (!is_array($att)) {
                throw new UserError($label . ' must be an object');
            }
            $name = is_string($att['filename'] ?? null) && $att['filename'] !== '' ? $att['filename'] : null;
            $mime = null;
            if (isset($att['content_base64'])) {
                $data = base64_decode(preg_replace('/\s+/', '', (string) $att['content_base64']) ?? '', true);
                if ($data === false) {
                    throw new UserError($label . '.content_base64 is not valid base64');
                }
            } elseif (isset($att['content_text'])) {
                $data = (string) $att['content_text'];
            } elseif (isset($att['uid'], $att['section'])) {
                $src = isset($att['account']) ? $this->mail->account((string) $att['account']) : $acc;
                $p = $this->mail->imap($src)->part((string) ($att['folder'] ?? 'INBOX'), (int) $att['uid'], (string) $att['section'], Mime::MAX_ATTACHMENT_BYTES);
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
            $out[] = ['name' => $name, 'mime' => $mime, 'data' => $data];
        }
        Mime::checkBudget($out);
        return $out;
    }

    /** Plain addresses from a header value like 'A <a@x>, "B, C" <b@y>, c@z'. */
    private static function addrs(string $value): array
    {
        preg_match_all('/<([^<>\s]+@[^<>\s]+)>|([^\s<>,;"]+@[^\s<>,;"]+)/', $value, $m);
        $out = [];
        foreach ($m[1] as $i => $angle) {
            $out[] = $angle !== '' ? $angle : $m[2][$i];
        }
        return $out;
    }

    private static function attachmentSummary(array $atts): array
    {
        return array_map(fn ($x) => ['filename' => $x['name'], 'mime_type' => $x['mime'], 'size_bytes' => strlen($x['data'])], $atts);
    }
}
