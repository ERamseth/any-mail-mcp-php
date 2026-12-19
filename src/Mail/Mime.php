<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\UserError;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\Header\IHeader;
use finfo;

/**
 * Builds RFC 5322 / MIME messages.
 *
 * Compose array: to, cc, bcc (string[]), subject, body (plain text), html (?string),
 * in_reply_to, references (string[] of <message-ids>), attachments (list of
 * [name, mime, data]), inline (list of [cid, name, mime, data] for multipart/related),
 * channel (true: the e-mail carries text or files of the instruction channel, see CHANNEL).
 */
final class Mime
{
    public const MAX_ATTACHMENTS = 20;
    public const MAX_ATTACHMENT_BYTES = 15_000_000;
    /**
     * Header of an e-mail that carries files the AI passed on without being allowed to open them. With it the files stay
     * closed in the copy too – in Drafts, in Sent and where the e-mail arrives (see MailService::attachmentsClosed()).
     */
    public const UNCONFIRMED = 'X-Unconfirmed-Attachments';
    /**
     * Header of an e-mail that carries text or files of an e-mail to the instruction address of the mailbox: what is taken from
     * it goes to instructors only, like what is taken from the original (see Instructions::internal()).
     */
    public const CHANNEL = 'X-Instruction-Channel';

    public static function build(string $fromEmail, string $fromName, array $c): string
    {
        $to = $c['to'] ?? []; // may be empty for a draft
        $subject = (string) ($c['subject'] ?? '');
        if (preg_match('/[\r\n]/', $subject)) {
            throw new UserError('Subject must be a single line');
        }
        $html = $c['html'] ?? null;
        $body = (string) ($c['body'] ?? '');
        if ($body === '' && $html !== null) {
            $body = self::htmlToText($html);
        }
        // One address per line, so long lists stay under the 998-character line limit (RFC 5322).
        $headers = ['From: ' . self::mailbox($fromEmail, $fromName)];
        if ($to !== []) {
            $headers[] = 'To: ' . implode(",\r\n ", $to);
        }
        if (!empty($c['cc'])) {
            $headers[] = 'Cc: ' . implode(",\r\n ", $c['cc']);
        }
        if (!empty($c['in_reply_to'])) {
            $headers[] = 'In-Reply-To: ' . $c['in_reply_to'];
        }
        if (!empty($c['references'])) {
            $headers[] = 'References: ' . implode("\r\n ", $c['references']);
        }
        array_push($headers,
            'Subject: ' . self::subject($subject),
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: ' . self::messageId($fromEmail),
            'MIME-Version: 1.0',
        );
        if (self::unconfirmed($c)) {
            $headers[] = self::UNCONFIRMED . ': yes'; // goes out with the e-mail, so the files stay closed wherever it arrives
        }
        if ($c['channel'] ?? false) {
            $headers[] = self::CHANNEL . ': yes';
        }

        $part = self::textPart('plain', $body);
        if ($html !== null) {
            if (!preg_match('~<html\b~i', $html)) {
                $html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>';
            }
            $htmlPart = self::textPart('html', $html);
            if (!empty($c['inline'])) {
                $rel = self::boundary('rel');
                $p = 'Content-Type: multipart/related; boundary="' . $rel . "\"\r\n\r\n--" . $rel . "\r\n" . $htmlPart;
                foreach ($c['inline'] as $img) {
                    $fn = self::safeFilename($img['name']);
                    $p .= '--' . $rel . "\r\nContent-Type: " . $img['mime'] . '; name="' . $fn . "\"\r\n"
                        . "Content-Transfer-Encoding: base64\r\nContent-ID: <" . $img['cid'] . ">\r\n"
                        . 'Content-Disposition: inline; filename="' . $fn . "\"\r\n\r\n"
                        . chunk_split(base64_encode($img['data']), 76, "\r\n");
                }
                $htmlPart = $p . '--' . $rel . "--\r\n";
            }
            $alt = self::boundary('alt');
            $part = 'Content-Type: multipart/alternative; boundary="' . $alt . "\"\r\n\r\n--" . $alt . "\r\n"
                . $part . '--' . $alt . "\r\n" . $htmlPart . '--' . $alt . "--\r\n";
        }

        $atts = $c['attachments'] ?? [];
        if ($atts === []) {
            return implode("\r\n", $headers) . "\r\n" . $part;
        }
        self::checkBudget($atts);
        $b = self::boundary('mix');
        $headers[] = 'Content-Type: multipart/mixed; boundary="' . $b . '"';
        $out = implode("\r\n", $headers) . "\r\n\r\nThis is a multi-part message in MIME format.\r\n\r\n--" . $b . "\r\n" . $part;
        foreach ($atts as $att) {
            $out .= self::attachmentPart($att, $b);
        }
        return $out . '--' . $b . "--\r\n";
    }

    /** The message as it goes over the wire: without Bcc header lines. */
    public static function withoutBcc(string $raw): string
    {
        [$head, $body] = array_pad(preg_split('/\r?\n\r?\n/', $raw, 2) ?: [], 2, '');
        $lines = array_filter(self::headerLines($head), fn ($l) => !preg_match('/^bcc\s*:/i', $l));
        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    /** Copy for Sent/Drafts: same message plus the Bcc header (never sent on the wire). */
    public static function withBcc(string $message, array $bcc): string
    {
        return $bcc === [] ? $message : 'Bcc: ' . implode(",\r\n ", $bcc) . "\r\n" . $message;
    }

    public static function textPart(string $subtype, string $text): string
    {
        return 'Content-Type: text/' . $subtype . "; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n");
    }

    public static function attachmentPart(array $att, string $boundary): string
    {
        $n = $att['name'];
        // Every parameter on its own line and long names split, so no header line gets near the
        // 998-character limit: encoded words (read by most programs) plus RFC 2231 continuations.
        $quoted = '"' . self::encodedWord($n) . '"';
        $disp = 'Content-Disposition: attachment;' . "\r\n filename=" . $quoted;
        if (!self::isAscii($n)) {
            preg_match_all('/(?:%[0-9A-F]{2}|[^%]){1,20}/', rawurlencode($n), $chunks);
            if (count($chunks[0]) === 1) {
                $disp .= ";\r\n filename*=UTF-8''" . $chunks[0][0];
            } else {
                foreach ($chunks[0] as $i => $chunk) {
                    $disp .= ";\r\n filename*" . $i . '*=' . ($i === 0 ? "UTF-8''" : '') . $chunk;
                }
            }
        }
        $head = '--' . $boundary . "\r\nContent-Type: " . $att['mime'] . ";\r\n name=" . $quoted . "\r\n" . $disp;
        if ($att['mime'] === 'message/rfc822' && !($att['unconfirmed'] ?? false) && preg_match('/[^\x01-\x7f]|[^\r\n]{999}/', $att['data']) === 0) {
            // An attached e-mail as it is (RFC 2046, 5.2.1 allows no base64 there); one with 8-bit text is still sent as base64.
            // So is one that was passed on unread: it is known again by its bytes (MailService::rememberPassedOn()), and
            // writing it as lines changes the line ends.
            return $head . "\r\nContent-Transfer-Encoding: 7bit\r\n\r\n" . rtrim(str_replace(["\r\n", "\n"], ["\n", "\r\n"], $att['data']), "\r\n") . "\r\n";
        }
        return $head . "\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($att['data']), 76, "\r\n");
    }

    public static function checkBudget(array $atts): void
    {
        if (count($atts) > self::MAX_ATTACHMENTS) {
            throw new UserError('Too many attachments (max ' . self::MAX_ATTACHMENTS . ')');
        }
        $total = array_sum(array_map(fn ($a) => strlen($a['data']), $atts));
        if ($total > self::MAX_ATTACHMENT_BYTES) {
            throw new UserError(sprintf('Attachments total %.1f MB; the limit is %d MB', $total / 1e6, self::MAX_ATTACHMENT_BYTES / 1e6));
        }
    }

    // ------------------------------------------------------------ addresses and headers

    public static function address(string $s): string
    {
        $s = trim($s);
        $s = preg_replace('/^"(?:[^"\\\\]|\\\\.)*"\s*(?=<)/s', '', $s) ?? $s; // a quoted name may contain anything
        if (preg_match('/^[^<>]*<([^<>]+)>\s*$/', $s, $m)) {
            $s = trim($m[1]);
        }
        if (preg_match('/[\r\n]/', $s) || !filter_var($s, FILTER_VALIDATE_EMAIL)) {
            throw new UserError('Invalid e-mail address: ' . $s);
        }
        return $s;
    }

    /**
     * "a@x.ch, B <b@y.ch>" or a list → unique plain addresses. A name in double quotes may contain commas;
     * without quotes it is not clear what belongs together, and that is an error rather than a guess.
     */
    public static function addressList(mixed $v, string $field): array
    {
        if ($v === null || $v === '' || $v === []) {
            return [];
        }
        if (is_string($v)) {
            preg_match_all('/(?:"(?:[^"\\\\]|\\\\.)*+"|"|[^,;"])+/s', $v, $m);
            $v = $m[0];
            foreach ($v as $x) {
                if (count($v) > 1 && trim($x) !== '' && !str_contains($x, '@')) {
                    throw new UserError('Invalid e-mail address: ' . trim($x) . '. Put a name that contains a comma in double quotes: "Doe, Jane" <jane@example.com>');
                }
            }
        }
        if (!is_array($v)) {
            throw new UserError($field . ' must be a comma-separated string');
        }
        $out = [];
        foreach ($v as $x) {
            if (is_string($x) && trim($x) !== '') {
                $out[strtolower(self::address($x))] ??= self::address($x);
            }
        }
        return array_values($out);
    }

    /** @return list<string> plain addresses of a parsed To/Cc/... header; text in a display name is never taken for one */
    public static function headerAddresses(?IHeader $h): array
    {
        return $h instanceof AddressHeader ? array_map(fn ($a) => $a->getEmail(), $h->getAddresses()) : [];
    }

    /** "Name <address>" to show and to use in to/cc/bcc again: the name is quoted if it could be taken for another address. */
    public static function display(string $name, string $email): string
    {
        $name = trim($name);
        if ($name === '' || strcasecmp($name, $email) === 0) {
            return $email;
        }
        return (preg_match('/[,;:<>"@\\\\()]/', $name) ? '"' . addcslashes($name, '"\\') . '"' : $name) . ' <' . $email . '>';
    }

    /** Plain text as HTML: escaped, line breaks kept. */
    public static function textToHtml(string $text): string
    {
        return nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }

    /** The domain part of an e-mail address ('' if there is no @). */
    public static function domain(string $email): string
    {
        return substr((string) strrchr($email, '@'), 1);
    }

    /** A new random Message-ID header value for mail sent from $fromEmail. */
    public static function messageId(string $fromEmail): string
    {
        return '<' . bin2hex(random_bytes(16)) . '@' . self::domain($fromEmail) . '>';
    }

    public static function mailbox(string $email, string $name): string
    {
        $name = trim(preg_replace('/[\r\n"]+/', ' ', $name) ?? '');
        return $name === '' ? '<' . $email . '>' : self::encodedWord($name, true) . ' <' . $email . '>';
    }

    /**
     * RFC 2047 encoded word(s) for non-ASCII text, each at most 75 characters (RFC 2047 limit) and on its own line.
     * Printable ASCII stays as it is, quoted where needed in the name before an address ($phrase).
     */
    public static function encodedWord(string $s, bool $phrase = false): string
    {
        if (self::isAscii($s)) {
            return $phrase && preg_match('/[()<>@,;:\\\\".\[\]]/', $s) ? '"' . $s . '"' : $s;
        }
        if (!mb_check_encoding($s, 'UTF-8')) {
            return '=?UTF-8?B?' . base64_encode($s) . '?=';
        }
        return self::base64Words($s);
    }

    /** The subject, folded at spaces when long (or encoded where that does not work). */
    private static function subject(string $s): string
    {
        if (strlen($s) <= 70 || !self::isAscii($s)) {
            return self::encodedWord($s);
        }
        // A word too long for one line, or spaces that folding would lose: encode instead.
        return preg_match('/[^ ]{901}|  |^ | $/D', $s) ? self::base64Words($s) : wordwrap($s, 76, "\r\n ");
    }

    /** Printable ASCII only. */
    private static function isAscii(string $s): bool
    {
        return preg_match('/^[\x20-\x7e]*$/D', $s) === 1;
    }

    /** Text that is not UTF-8 is taken as Windows-1252, the usual culprit. */
    public static function toUtf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    /** UTF-8 text as encoded words of at most 45 bytes, one per line. */
    private static function base64Words(string $s): string
    {
        $words = [''];
        foreach (mb_str_split($s) as $ch) {
            if (strlen(end($words) . $ch) > 45) { // 45 bytes = 60 base64 characters + 12 for =?UTF-8?B??=
                $words[] = '';
            }
            $words[array_key_last($words)] .= $ch;
        }
        return implode("\r\n ", array_map(fn ($w) => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
    }

    public static function decodeHeader(?string $s): string
    {
        if ($s === null || $s === '') {
            return '';
        }
        if (!str_contains($s, '=?')) {
            return $s; // nothing encoded (ImapEngine already returns decoded UTF-8 for most fields)
        }
        if (function_exists('iconv_mime_decode')) {
            $d = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($d)) {
                return $d;
            }
        }
        return mb_decode_mimeheader($s);
    }

    /** @return string[] message-ids including angle brackets */
    public static function messageIds(?string $value): array
    {
        preg_match_all('/<[^<>\s\x00-\x1f\x7f]+@[^<>\s\x00-\x1f\x7f]+>/', (string) $value, $m);
        return array_values(array_unique($m[0]));
    }

    /**
     * Whether a compose array carries a file that was closed for the AI where it was taken from
     * (attachments marked 'unconfirmed', see MailService::attachmentsClosed()).
     */
    public static function unconfirmed(array $c): bool
    {
        return in_array(true, array_column($c['attachments'] ?? [], 'unconfirmed'), true);
    }

    /** The header fields of a raw header block, each with its continuation lines. @return list<string> */
    public static function headerLines(string $head): array
    {
        return preg_split('/\r?\n(?![ \t])/', $head) ?: [];
    }

    /** A link address without what readers leave out when they write it: scheme, www and a slash at the end. */
    public static function bareLink(string $url): string
    {
        return rtrim((string) preg_replace('~^(https?://(www\.)?|mailto:|tel:)~i', '', $url), '/');
    }

    /** Unfolded header map (lower-case names, first occurrence) from a raw header block. */
    public static function parseHeaders(string $raw): array
    {
        $h = [];
        foreach (explode("\n", preg_replace('/\r?\n[ \t]+/', ' ', $raw) ?? '') as $line) {
            if (preg_match('/^([^:\s]+):\s*(.*)$/', rtrim($line, "\r"), $m)) {
                $h[strtolower($m[1])] ??= trim($m[2]);
            }
        }
        return $h;
    }

    // ------------------------------------------------------------ files

    public static function safeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim(preg_replace('/[\x00-\x1f\x7f"]+/u', '', $name) ?? '');
        if ($name === '' || $name === '.' || $name === '..') {
            throw new UserError('Invalid attachment filename');
        }
        return mb_substr($name, 0, 150);
    }

    public static function guessMime(string $name, string $data = ''): string
    {
        static $byExt = [
            'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv', 'tsv' => 'text/tab-separated-values',
            'md' => 'text/markdown', 'html' => 'text/html', 'htm' => 'text/html', 'json' => 'application/json',
            'xml' => 'application/xml', 'ics' => 'text/calendar', 'vcf' => 'text/vcard', 'eml' => 'message/rfc822',
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
            'svg' => 'image/svg+xml', 'heic' => 'image/heic', 'zip' => 'application/zip',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
            'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
            'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
        ];
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (isset($byExt[$ext])) {
            return $byExt[$ext];
        }
        if ($data !== '' && class_exists(finfo::class)) {
            $m = (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
            if (is_string($m) && preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', $m)) {
                return $m;
            }
        }
        return 'application/octet-stream';
    }

    // ------------------------------------------------------------ text

    public static function htmlToText(string $html): string
    {
        $t = preg_replace(
            ['~<(script|style|head)\b.*?</\1>~is', '~<br\s*/?>~i', '~</(p|div|h[1-6]|tr|table|blockquote)>~i', '~</li>~i', '~<li\b[^>]*>~i', '~</t[dh]>~i'],
            ['', "\n", "\n\n", "\n", '- ', "\t"],
            $html,
        ) ?? $html;
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/[ \t]+\n/', "\n", $t) ?? $t;
        return trim(preg_replace("/\n{3,}/", "\n\n", $t) ?? $t);
    }

    public static function boundary(string $kind): string
    {
        return '=_' . $kind . '_' . bin2hex(random_bytes(12));
    }
}
