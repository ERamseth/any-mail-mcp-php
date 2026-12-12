<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Account;
use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\I18n;
use AnyMailMcp\UserError;
use DirectoryTree\ImapEngine\MessageInterface;
use Throwable;

/** All mailbox operations behind the MCP tools. Accounts are normalized arrays (see Account). */
final class MailService
{
    public const MAX_GET_ATTACHMENT_BYTES = 25_000_000;

    /** @var array<string, Imap> */
    private array $imap = [];

    public function __construct(
        private readonly Config $cfg,
        private readonly Crypto $crypto,
        private readonly Signature $signature,
    ) {
    }

    public function account(string $email): array
    {
        return Account::withSecrets($this->cfg->account($email), $this->crypto);
    }

    public function imap(array $acc): Imap
    {
        return $this->imap[$acc['email']] ??= new Imap($acc);
    }

    // ================================================================ reading

    public function listAccounts(): array
    {
        $out = [];
        foreach ($this->cfg->accounts() as $a) {
            $out[] = ['account' => $a['email'], 'name' => $a['name'], 'language' => $a['language'],
                'can_send' => $a['permissions']['send'], 'can_move' => $a['permissions']['move'],
                'can_delete' => $a['permissions']['delete'], 'can_manage_folders' => $a['permissions']['folders']];
        }
        return ['accounts' => $out];
    }

    public function listFolders(array $acc, bool $withCounts): array
    {
        $im = $this->imap($acc);
        $special = [];
        foreach (['sent', 'drafts', 'trash'] as $k) {
            if ($n = $im->specialFolder($k)) {
                $special[$n] = $k;
            }
        }
        $out = [];
        foreach ($im->folders() as $f) {
            if (in_array('\\noselect', array_map('strtolower', $f['flags']), true)) {
                continue;
            }
            $row = ['name' => $f['name']];
            if ($role = $special[$f['name']] ?? $f['special']) {
                $row['role'] = $role;
            }
            if ($withCounts) {
                $row += $im->status($f['name']);
            }
            $out[] = $row;
        }
        return ['account' => $acc['email'], 'folders' => $out];
    }

    public function listMessages(array $acc, string $folder, array $filters, int $limit, int $offset): array
    {
        $im = $this->imap($acc);
        $uids = $im->search($folder, $filters);
        $page = array_slice($uids, $offset, $limit);
        $msgs = $im->summaries($folder, $page);
        return ['account' => $acc['email'], 'folder' => $folder, 'total_matches' => count($uids), 'offset' => $offset,
            'returned' => count($msgs), 'has_more' => $offset + count($msgs) < count($uids), 'messages' => $msgs];
    }

    public function readMessage(array $acc, string $folder, int $uid, bool $markSeen, bool $includeHtml): array
    {
        $im = $this->imap($acc);
        $m = $im->fetch($folder, $uid);
        $h = Mime::parseHeaders($im->rawHeader($m));
        $body = $im->body($m);
        $out = ['account' => $acc['email'], 'folder' => $folder] + $im->summary($m);
        if ($cc = $m->cc()) {
            $out['cc'] = implode(', ', array_map([Imap::class, 'fmt'], $cc));
        }
        if ($rt = $m->replyTo()) {
            $out['reply_to'] = Imap::fmt($rt);
        }
        $out['message_id'] = Mime::messageIds($h['message-id'] ?? '')[0] ?? null;
        $out['text'] = $body['text'] !== '' ? $body['text'] : Mime::htmlToText($body['html']);
        if ($body['html'] !== '') {
            $out['has_html'] = true;
            if ($includeHtml) {
                $out['html'] = $body['html'];
            }
        }
        $out['attachments'] = $body['attachments'];
        if ($inv = $this->findInvite($im, $folder, $uid, $body)) {
            $out['invite'] = Invite::public($inv);
        }
        if ($markSeen && !$out['seen']) {
            $im->setFlags($folder, [$uid], ['seen' => true]);
            $out['seen'] = true;
        }
        return $out;
    }

    public function getThread(array $acc, string $folder, int $uid, bool $includeBodies): array
    {
        $im = $this->imap($acc);
        $m = $im->fetch($folder, $uid, false);
        $ids = self::threadIds(Mime::parseHeaders($im->rawHeader($m)));
        $core = trim(preg_replace('/^(\s*(re|aw|wg|fw|fwd|antw|sv|vs|tr)(\[\d+\])?\s*:\s*)+/i', '', (string) $m->subject()) ?? '');
        $folders = array_values(array_unique(array_filter([$folder, 'INBOX', $im->specialFolder('sent')])));
        $found = [];
        foreach ($folders as $f) {
            try {
                $cands = $core !== '' ? array_slice($im->search($f, ['subject' => mb_substr($core, 0, 120)]), 0, 200) : [];
                if ($f === $folder && !in_array($uid, $cands, true)) {
                    $cands[] = $uid;
                }
                foreach ($cands as $c) {
                    $cm = $im->fetch($f, $c, $includeBodies);
                    $ch = Mime::parseHeaders($im->rawHeader($cm));
                    $cids = self::threadIds($ch);
                    $linked = ($f === $folder && $c === $uid) || ($ids !== [] && array_intersect($ids, $cids) !== []);
                    if (!$linked) {
                        continue;
                    }
                    $mid = Mime::messageIds($ch['message-id'] ?? '')[0] ?? ($f . '#' . $c);
                    if (isset($found[$mid])) {
                        continue;
                    }
                    $s = $im->summary($cm) + ['folder' => $f, 'message_id' => $mid];
                    if ($includeBodies) {
                        $b = $im->body($cm);
                        $s['text'] = mb_substr($b['text'] !== '' ? $b['text'] : Mime::htmlToText($b['html']), 0, 8000);
                        $s['attachments'] = $b['attachments'];
                    }
                    $found[$mid] = $s;
                }
            } catch (UserError) {
                continue;
            }
        }
        $list = array_values($found);
        usort($list, fn ($x, $y) => (strtotime($x['date']) ?: 0) <=> (strtotime($y['date']) ?: 0));
        return ['account' => $acc['email'], 'subject' => $core, 'count' => count($list), 'messages' => $list];
    }

    /** @return array result; for images contains image_data/image_mime which the tool layer turns into image content */
    public function getAttachment(array $acc, string $folder, int $uid, string $section, string $format): array
    {
        $p = $this->imap($acc)->part($folder, $uid, $section, self::MAX_GET_ATTACHMENT_BYTES);
        $meta = ['account' => $acc['email'], 'folder' => $folder, 'uid' => $uid, 'section' => $section,
            'filename' => $p['name'], 'mime_type' => $p['mime'], 'size_bytes' => strlen($p['data'])];
        if ($format === 'base64') {
            if (strlen($p['data']) > 5_000_000) {
                throw new UserError('Attachment too large for base64 output (max 5 MB); use format text or image');
            }
            return $meta + ['content_base64' => base64_encode($p['data'])];
        }
        $image = AttachmentReader::isImage($p['name'], $p['mime']);
        if ($format === 'image' || ($format === 'auto' && $image)) {
            return $meta + AttachmentReader::image($p['data']);
        }
        return $meta + AttachmentReader::text($p['data'], $p['name']);
    }

    // ================================================================ organizing

    public function setFlags(array $acc, string $folder, array $uids, array $flags): array
    {
        if ($flags === []) {
            throw new UserError('Set at least one of seen, flagged, answered');
        }
        $this->imap($acc)->setFlags($folder, $uids, $flags);
        return ['updated' => count($uids), 'folder' => $folder, 'uids' => $uids, 'flags' => $flags];
    }

    public function moveMessages(array $acc, string $folder, array $uids, string $target): array
    {
        Account::requirePermission($acc, 'move', 'Moving messages');
        if ($folder === $target) {
            throw new UserError('Source and target folder are the same');
        }
        $this->imap($acc)->move($folder, $uids, $target);
        return ['moved' => count($uids), 'from' => $folder, 'to' => $target, 'uids' => $uids,
            'note' => 'Messages get new UIDs in the target folder'];
    }

    public function deleteMessages(array $acc, string $folder, array $uids, bool $permanent): array
    {
        Account::requirePermission($acc, 'delete', 'Deleting messages');
        $im = $this->imap($acc);
        $trash = $im->specialFolder('trash');
        if ($permanent || $trash === null || strcasecmp($folder, $trash) === 0) {
            if (!$permanent && $trash === null) {
                throw new UserError('No trash folder found; set it in the account settings or pass permanent true to delete for good');
            }
            $im->expunge($folder, $uids);
            return ['deleted_permanently' => count($uids), 'folder' => $folder, 'uids' => $uids];
        }
        $im->move($folder, $uids, $trash);
        return ['moved_to_trash' => count($uids), 'from' => $folder, 'trash_folder' => $trash, 'uids' => $uids];
    }

    public function createFolder(array $acc, string $name): array
    {
        Account::requirePermission($acc, 'folders', 'Folder management');
        $this->imap($acc)->createFolder($name);
        return ['created' => $name];
    }

    public function renameFolder(array $acc, string $from, string $to): array
    {
        Account::requirePermission($acc, 'folders', 'Folder management');
        $this->assertNotSystemFolder($acc, $from);
        $this->imap($acc)->renameFolder($from, $to);
        return ['renamed' => $from, 'to' => $to];
    }

    public function deleteFolder(array $acc, string $name): array
    {
        Account::requirePermission($acc, 'folders', 'Folder management');
        $this->assertNotSystemFolder($acc, $name);
        $im = $this->imap($acc);
        $st = $im->status($name);
        $im->folder($name);
        if (($st['messages'] ?? 0) > 0) {
            throw new UserError('Folder is not empty (' . $st['messages'] . ' messages); move or delete them first');
        }
        foreach ($im->folders() as $f) {
            if ($f['name'] !== $name && $f['delimiter'] !== '' && str_starts_with($f['name'], $name . $f['delimiter'])) {
                throw new UserError('Folder has subfolders (' . $f['name'] . '); delete those first');
            }
        }
        $im->deleteFolder($name);
        return ['deleted_folder' => $name];
    }

    private function assertNotSystemFolder(array $acc, string $name): void
    {
        $im = $this->imap($acc);
        $system = array_filter(['INBOX', $im->specialFolder('sent'), $im->specialFolder('drafts'), $im->specialFolder('trash')]);
        foreach ($system as $s) {
            if (strcasecmp($s, $name) === 0) {
                throw new UserError('"' . $name . '" is a system folder and cannot be renamed or deleted');
            }
        }
    }

    // ================================================================ composing and sending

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
        $msg = Mime::build($acc['email'], $acc['name'], $c);
        return $this->deliver($acc, $msg, array_merge($c['to'], $c['cc'], $c['bcc']), Mime::withBcc($msg, $c['bcc']))
            + ['attachments' => self::attachmentSummary($c['attachments'])];
    }

    public function saveDraft(array $acc, array $c, ?int $replaceUid = null): array
    {
        $im = $this->imap($acc);
        $drafts = $im->requireSpecial('drafts');
        $msg = Mime::withBcc(Mime::build($acc['email'], $acc['name'], $c), $c['bcc']);
        $uid = $im->append($drafts, $msg, ['\\Draft', '\\Seen']);
        $out = ['saved_as_draft' => true, 'account' => $acc['email'], 'folder' => $drafts, 'uid' => $uid,
            'to' => $c['to'], 'subject' => $c['subject'], 'attachments' => self::attachmentSummary($c['attachments'])];
        if ($replaceUid !== null) {
            try {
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
        $im = $this->imap($acc);
        $folder ??= $im->requireSpecial('drafts');
        $raw = $im->raw($folder, $uid);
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
            $add[] = 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr((string) strrchr($acc['email'], '@'), 1) . '>';
        }
        $body = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $body);
        $r = $this->deliver($acc, implode("\r\n", array_merge($wire, $add)) . "\r\n\r\n" . $body, $rcpt,
            implode("\r\n", array_merge($stored, $add)) . "\r\n\r\n" . $body);
        if ($r['sent'] === true) {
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
        $im = $this->imap($acc);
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
            $text = $b['text'] !== '' ? $b['text'] : Mime::htmlToText($b['html']);
            $head = I18n::t($lang, 'quote.header') . "\n" . I18n::t($lang, 'quote.from') . ': ' . Imap::fmt($m->from())
                . "\n" . I18n::t($lang, 'quote.date') . ': ' . ($h['date'] ?? '') . "\n" . I18n::t($lang, 'quote.subject') . ': ' . $subject;
            $c['body'] = rtrim($c['body']) . "\n\n" . $head . "\n\n" . $text;
            if ($c['html'] !== null) {
                $orig = $b['html'] !== '' ? (preg_replace('~^.*<body[^>]*>|</body>.*$~is', '', $b['html']) ?? '') : nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
                $c['html'] .= '<br><br><div>' . nl2br(htmlspecialchars($head, ENT_QUOTES, 'UTF-8')) . '</div>'
                    . '<blockquote style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">' . $orig . '</blockquote>';
            }
            if ($forward && ($args['include_attachments'] ?? true) !== false) {
                $orig = [];
                foreach ($b['attachments'] as $meta) {
                    $p = $im->part($folder, $uid, $meta['section'], Mime::MAX_ATTACHMENT_BYTES);
                    $orig[] = ['name' => Mime::safeFilename($p['name']), 'mime' => $p['mime'], 'data' => $p['data']];
                }
                $c['attachments'] = array_merge($orig, $c['attachments']);
                Mime::checkBudget($c['attachments']);
            }
        }
        return $c;
    }

    public function respondInvite(array $acc, string $folder, int $uid, string $response, ?string $comment, bool $send): array
    {
        $map = ['accept' => 'ACCEPTED', 'decline' => 'DECLINED', 'tentative' => 'TENTATIVE'];
        if (!isset($map[$response])) {
            throw new UserError('response must be accept, decline or tentative');
        }
        if ($send) {
            Account::requirePermission($acc, 'send', 'Sending');
        }
        $im = $this->imap($acc);
        $m = $im->fetch($folder, $uid);
        $inv = $this->findInvite($im, $folder, $uid, $im->body($m));
        if ($inv === null) {
            throw new UserError('No calendar invitation found in this message');
        }
        if ($inv['method'] !== 'REQUEST') {
            throw new UserError('This message is a calendar ' . ($inv['method'] ?: 'object') . ', not an invitation (REQUEST)');
        }
        $org = $inv['organizer'];
        if (!filter_var($org, FILTER_VALIDATE_EMAIL)) {
            $org = (string) (($m->replyTo() ?? $m->from())?->email() ?? '');
        }
        $org = Mime::address($org);
        $verb = I18n::t($acc['language'], 'invite.' . $response);
        $c = [
            'to' => [$org], 'cc' => [], 'bcc' => [],
            'subject' => $verb . ': ' . $inv['summary'],
            'body' => $verb . ': ' . $inv['summary'] . ($comment ? "\n\n" . $comment : ''),
            'html' => null,
            'attachments' => [['name' => 'invite.ics', 'mime' => 'text/calendar; method=REPLY; charset=UTF-8',
                'data' => Invite::reply($inv, $acc['email'], $map[$response], $comment)]],
        ];
        $out = ['invite' => Invite::public($inv), 'response' => $map[$response], 'organizer' => $org];
        if ($send) {
            return $out + $this->sendMessage($acc, $c);
        }
        return $out + $this->saveDraft($acc, $c) + ['note' => 'Saved as a draft. Call again with send true (after the user approved) to send it.'];
    }

    // ================================================================ helpers

    /** SMTP delivery plus copy to Sent. $stored is the Sent copy (includes Bcc). */
    private function deliver(array $acc, string $wire, array $recipients, string $stored): array
    {
        $r = Smtp::send($acc['smtp'], $acc['email'], array_values(array_unique($recipients)), $wire);
        $r = ['account' => $acc['email']] + $r;
        if ($r['sent'] !== true) {
            return $r;
        }
        if (!$acc['save_sent']) {
            return $r + ['saved_to_sent' => 'by_provider'];
        }
        try {
            $im = $this->imap($acc);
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
                $src = isset($att['account']) ? $this->account((string) $att['account']) : $acc;
                $p = $this->imap($src)->part((string) ($att['folder'] ?? 'INBOX'), (int) $att['uid'], (string) $att['section'], Mime::MAX_ATTACHMENT_BYTES);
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

    private function findInvite(Imap $im, string $folder, int $uid, array $body): ?array
    {
        if ($body['calendar'] !== '' && ($i = Invite::parse($body['calendar']))) {
            return $i;
        }
        foreach ($body['attachments'] as $att) {
            if (preg_match('/\.ics$/i', $att['name']) || str_starts_with($att['mime_type'], 'text/calendar')) {
                $p = $im->part($folder, $uid, $att['section'], 2_000_000);
                if ($i = Invite::parse($p['data'])) {
                    return $i;
                }
            }
        }
        return null;
    }

    private static function threadIds(array $h): array
    {
        return array_values(array_unique(array_merge(
            Mime::messageIds($h['message-id'] ?? ''),
            Mime::messageIds($h['references'] ?? ''),
            Mime::messageIds($h['in-reply-to'] ?? ''),
        )));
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
