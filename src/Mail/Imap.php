<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\UserError;
use DirectoryTree\ImapEngine\BodyStructureCollection;
use DirectoryTree\ImapEngine\BodyStructurePart;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\Support\Str;
use Throwable;

/**
 * Thin adapter over ImapEngine (pure PHP, no ext-imap). Folder names are UTF-8 everywhere in
 * this class; UIDs are IMAP UIDs of the given folder. One instance = one connection.
 */
final class Imap
{
    /** Charset names mail programs use that mbstring knows under another name. */
    private const CHARSET_ALIASES = [
        'ISO-8859-1' => 'Windows-1252', 'KS_C_5601-1987' => 'CP949', 'KS_C_5601-1989' => 'CP949', 'EUC-KR' => 'CP949',
        'ISO-8859-8-I' => 'ISO-8859-8', 'GB2312' => 'GB18030', 'GBK' => 'GB18030', 'WINDOWS-874' => 'CP874',
    ];

    /** Larger text parts are not read, and not more than this in total per message. */
    private const MAX_TEXT_BYTES = 4_000_000;

    /** The search filters that take words to look for (see search()). */
    public const TEXT_FILTERS = ['from', 'to', 'cc', 'subject', 'text', 'body'];

    private ?Mailbox $mailbox = null;
    private ?array $folderCache = null;
    /** @var array<string, FolderInterface> folders already looked up on the server, by UTF-8 name */
    private array $folderObjects = [];

    /** Names that mark a special folder when the server flags none, in order of preference. */
    private const SPECIAL_NAMES = [
        'sent' => ['Sent', 'Sent Items', 'Sent Messages', 'Gesendet', 'Gesendete Elemente', 'Gesendete Objekte', 'Envoyés', '[Gmail]/Sent Mail'],
        'drafts' => ['Drafts', 'Entwürfe', 'Brouillons', '[Gmail]/Drafts'],
        'trash' => ['Trash', 'Deleted Items', 'Deleted Messages', 'Papierkorb', 'Gelöschte Elemente', 'Corbeille', '[Gmail]/Trash', '[Gmail]/Bin'],
        'junk' => ['Spam', 'Junk', 'Junk E-mail', '[Gmail]/Spam'],
    ];

    /** @param array $account normalized account with decrypted imap password */
    public function __construct(private readonly array $account)
    {
    }

    public function __destruct()
    {
        try {
            $this->mailbox?->disconnect();
        } catch (Throwable) {
        }
    }

    public function mailbox(): Mailbox
    {
        if ($this->mailbox !== null) {
            return $this->mailbox;
        }
        $s = $this->account['imap'];
        if (!preg_match('/^[a-z0-9.-]+$/i', $s['host'])) {
            throw new UserError('IMAP host is not configured for ' . $this->account['email']);
        }
        $mb = new Mailbox([
            'host' => $s['host'],
            'port' => $s['port'],
            'encryption' => match ($s['encryption']) { 'starttls' => 'starttls', 'none' => 'tcp', default => 'ssl' },
            'validate_cert' => $s['validate_cert'],
            'username' => $s['username'],
            'password' => $s['password'],
            'timeout' => 20,
        ]);
        try {
            $mb->connect(new ImapConnection(new ImapStream()));
        } catch (Throwable $e) {
            $msg = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';
            throw new UserError('IMAP connection to ' . $s['host'] . ':' . $s['port'] . ' failed: ' . mb_substr($msg, 0, 200));
        }
        return $this->mailbox = $mb;
    }

    // ------------------------------------------------------------ folders

    /** @return list<array{name: string, delimiter: string, special: ?string, flags: list<string>}> */
    public function folders(): array
    {
        if ($this->folderCache !== null) {
            return $this->folderCache;
        }
        $out = [];
        foreach ($this->mailbox()->folders()->get() as $f) {
            $this->folderObjects[Str::fromImapUtf7($f->path())] ??= $f;
            $flags = array_map('strtolower', $f->flags());
            $special = null;
            foreach (['sent', 'drafts', 'trash', 'junk', 'archive'] as $k) {
                if (in_array('\\' . $k, $flags, true)) {
                    $special = $k;
                }
            }
            $out[] = ['name' => Str::fromImapUtf7($f->path()), 'delimiter' => (string) $f->delimiter(), 'special' => $special, 'flags' => $f->flags()];
        }
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return $this->folderCache = $out;
    }

    public function folder(string $name): FolderInterface
    {
        if ($name === '' || preg_match('/[\x00-\x1f*%]/', $name)) {
            throw new UserError('Invalid folder name: ' . $name);
        }
        if (isset($this->folderObjects[$name])) {
            return $this->folderObjects[$name];
        }
        // INBOX always exists (RFC 3501), so it needs no lookup.
        $f = $name === 'INBOX' ? new Folder($this->mailbox(), $name) : $this->mailbox()->folders()->find($name);
        if ($f === null) {
            throw new UserError('Folder not found: "' . $name . '". Use list_folders to see the exact names.');
        }
        return $this->folderObjects[$name] = $f;
    }

    /** Forgets cached folder lists and lookups after the folder tree changed. */
    private function foldersChanged(): void
    {
        $this->folderCache = null;
        $this->folderObjects = [];
    }

    /** Resolve message-folder aliases only; folder creation, renaming and deletion remain literal. */
    public function resolveFolderName(string $name): string
    {
        $kind = ['sent' => 'sent', 'drafts' => 'drafts', 'trash' => 'trash', 'spam' => 'junk'][strtolower($name)] ?? null;
        if ($kind === null) {
            return $name;
        }
        $folders = $this->folders();
        foreach ($folders as $f) {
            if ($f['name'] === $name) {
                return $name;
            }
        }
        $resolved = $this->specialFolder($kind, true);
        foreach ($folders as $f) {
            if ($f['name'] === $resolved && self::selectable($f)) {
                return $resolved;
            }
        }
        throw new UserError('Folder not found: "' . $name . '". Use list_folders to see the exact names.');
    }

    /** Whether a folder from folders() can hold messages (it has no \Noselect flag). */
    public static function selectable(array $f): bool
    {
        return !in_array('\\noselect', array_map('strtolower', $f['flags']), true);
    }

    /** The folders that hold what the mailbox wrote itself: Sent and Drafts, as the server names them. @return list<string> */
    public function ownFolders(): array
    {
        return array_values(array_filter([$this->specialFolder('sent'), $this->specialFolder('drafts')]));
    }

    /** Configured name, else SPECIAL-USE flag, else a known common name. Alias lookup requires a unique match. */
    public function specialFolder(string $kind, bool $unique = false): ?string
    {
        $configured = $this->account['folders'][$kind] ?? null;
        if ($configured !== null) {
            return $configured;
        }
        $folders = array_values(array_filter($this->folders(), [self::class, 'selectable']));
        $flagged = array_values(array_filter($folders, fn ($f) => $f['special'] === $kind));
        if ($flagged !== []) {
            return !$unique || count($flagged) === 1 ? $flagged[0]['name'] : null;
        }
        $byLower = [];
        foreach ($folders as $f) {
            $byLower[strtolower($f['name'])][] = $f['name'];
        }
        $matches = [];
        foreach (self::candidates($kind) as $n) {
            foreach ($byLower[$n] ?? [] as $match) {
                $matches[] = $match;
            }
        }
        $matches = array_values(array_unique($matches));
        return $matches !== [] && (!$unique || count($matches) === 1) ? $matches[0] : null;
    }

    /**
     * The special-folder kind a folder with this name would be taken for when the server
     * flags none (see specialFolder), or null.
     */
    public static function specialKindOf(string $name): ?string
    {
        foreach (array_keys(self::SPECIAL_NAMES) as $kind) {
            if (in_array(strtolower($name), self::candidates($kind), true)) {
                return $kind;
            }
        }
        return null;
    }

    /** @return list<string> lower-case names marking a $kind folder, in order of preference */
    private static function candidates(string $kind): array
    {
        $names = [];
        foreach (self::SPECIAL_NAMES[$kind] ?? [] as $c) {
            array_push($names, strtolower($c), strtolower('INBOX.' . $c), strtolower('INBOX/' . $c));
        }
        return $names;
    }

    public function requireSpecial(string $kind): string
    {
        return $this->specialFolder($kind) ?? throw new UserError(
            'No ' . $kind . ' folder found for ' . $this->account['email'] . '; set it in the account settings.'
        );
    }

    /** @return array{messages: ?int, unseen: ?int} */
    public function status(string $name): array
    {
        try {
            $s = $this->folder($name)->status();
            return ['messages' => isset($s['MESSAGES']) ? (int) $s['MESSAGES'] : null, 'unseen' => isset($s['UNSEEN']) ? (int) $s['UNSEEN'] : null];
        } catch (Throwable) {
            return ['messages' => null, 'unseen' => null];
        }
    }

    public function createFolder(string $name): void
    {
        $this->assertValidName($name);
        $this->mailbox()->folders()->create($name);
        $this->foldersChanged();
    }

    public function renameFolder(string $from, string $to): void
    {
        $this->assertValidName($to);
        $this->folder($from)->move(Str::toImapUtf7($to)); // RENAME, unlike CREATE, does not encode the name itself
        $this->foldersChanged();
    }

    public function deleteFolder(string $name): void
    {
        $this->folder($name)->delete();
        $this->foldersChanged();
    }

    private function assertValidName(string $name): void
    {
        if ($name === '' || mb_strlen($name) > 200 || preg_match('/[\x00-\x1f*%]/', $name)) {
            throw new UserError('Invalid folder name');
        }
    }

    // ------------------------------------------------------------ messages

    /** @return int[] matching UIDs, newest (highest UID) first */
    public function search(string $folder, array $f): array
    {
        $q = $this->folder($folder)->messages();
        foreach (self::TEXT_FILTERS as $k) {
            if (isset($f[$k]) && $f[$k] !== '') {
                $q->{$k}((string) $f[$k]);
            }
        }
        if (isset($f['since'])) {
            $q->since($f['since']);
        }
        if (isset($f['before'])) {
            $q->before($f['before']);
        }
        foreach (['unseen' => ['unseen', 'seen'], 'flagged' => ['flagged', 'unflagged'], 'answered' => ['answered', 'unanswered']] as $k => [$yes, $no]) {
            if (isset($f[$k])) {
                $q->{$f[$k] ? $yes : $no}();
            }
        }
        try {
            $uids = array_map('intval', $q->uids()->all());
        } catch (ImapCommandException $e) {
            throw new UserError('The mail server rejected this search; try simpler filters (' . mb_substr($e->getMessage(), 0, 160) . ')');
        }
        rsort($uids, SORT_NUMERIC);
        return $uids;
    }

    /** Header/flag summaries for the given UIDs, in the given order. */
    public function summaries(string $folder, array $uids): array
    {
        $by = $this->fetchMany($folder, $uids, false);
        return array_values(array_map(fn ($u) => $this->summary($by[$u]), array_filter($uids, fn ($u) => isset($by[$u]))));
    }

    /**
     * What identifies each message whatever its folder is called and whichever number it has there: a hash of its header and size.
     * @return array<int, string> by UID; UIDs that do not exist are left out
     */
    public function fingerprints(string $folder, array $uids): array
    {
        $this->folder($folder)->select(true);
        return array_map(fn (MessageInterface $m) => hash('sha256', $m->size() . "\n" . $m->head()), $this->fetchMany($folder, $uids, false));
    }

    public function fetch(string $folder, int $uid, bool $structure = true): MessageInterface
    {
        $this->folder($folder)->select(true);
        return $this->fetchMany($folder, [$uid], $structure)[$uid] ?? throw self::notFound($folder, $uid);
    }

    /**
     * Several messages in one request, like fetch(); UIDs that no longer exist are left out.
     * A folder that is selected already (by the search that found the UIDs) is not selected again.
     * @return array<int, MessageInterface> by UID
     */
    public function fetchMany(string $folder, array $uids, bool $structure = true): array
    {
        if ($uids === []) {
            return [];
        }
        $this->folder($folder)->select();
        $q = $this->query($folder)->withHeaders()->withFlags()->withSize();
        $by = [];
        foreach (($structure ? $q->withBodyStructure() : $q)->byUids($uids) as $m) {
            $by[$m->uid()] = $m;
        }
        return $by;
    }

    /** A query on the folder without selecting it (unlike messages() of the library). */
    private function query(string $folder): UidQuery
    {
        return new UidQuery($this->folder($folder), new ImapQueryBuilder());
    }

    private static function notFound(string $folder, int $uid): UserError
    {
        return new UserError('Message UID ' . $uid . ' not found in "' . $folder . '"');
    }

    /** @param int $hidden increased by the number of invisible characters removed from the header texts */
    public function summary(MessageInterface $m, int &$hidden = 0): array
    {
        return [
            'uid' => $m->uid(),
            'subject' => Visible::cleanAll((string) $m->subject(), $hidden),
            'from' => Visible::cleanAll(self::fmt($m->from()), $hidden),
            'to' => Visible::cleanAll(self::fmtList($m->to()), $hidden),
            'date' => $m->date()?->toRfc2822String() ?? '',
            'seen' => self::hasFlag($m, '\\seen'),
            'flagged' => self::hasFlag($m, '\\flagged'),
            'answered' => self::hasFlag($m, '\\answered'),
            'size_bytes' => (int) $m->size(),
        ];
    }

    /** Header map of a fetched message, see Mime::parseHeaders(). */
    public static function headers(MessageInterface $m): array
    {
        return Mime::parseHeaders($m->head());
    }

    /**
     * Text, HTML, calendar part and attachment list, fetched part by part (never the whole message).
     * "skipped": size of text parts that were too large to read.
     * @return array{text: string, html: string, calendar: string, attachments: list<array>, skipped: int}
     */
    public function body(MessageInterface $m): array
    {
        $out = ['text' => '', 'html' => '', 'calendar' => '', 'attachments' => [], 'skipped' => 0];
        $structure = $m->bodyStructure();
        if ($structure === null) {
            return $out;
        }
        $m->folder()->select(); // parts are fetched by UID from the selected folder, which may have changed since
        $budget = self::MAX_TEXT_BYTES;
        $body = $this->textOf($m, $structure, $out, $budget);
        return ['text' => (string) $body['text'], 'html' => (string) $body['html']] + $out;
    }

    /**
     * The text of a part and everything in it, see BodyText; adds attachments, calendar and skipped sizes to $out.
     * @return array{text: ?string, html: ?string}
     */
    private function textOf(MessageInterface $m, BodyStructureCollection|BodyStructurePart $p, array &$out, int &$budget): array
    {
        $none = ['text' => null, 'html' => null];
        if ($p instanceof BodyStructureCollection) {
            $parts = [];
            foreach ($p->parts() as $child) {
                $parts[] = $this->textOf($m, $child, $out, $budget);
            }
            return BodyText::join($p->subtype(), $parts);
        }
        $name = $p->filename() !== null ? Mime::decodeHeader($p->filename()) : '';
        $type = strtolower($p->contentType());
        if (self::isText($p)) {
            if ($type === 'text/calendar' && $out['calendar'] !== '') {
                return $none;
            }
            if ((int) $p->size() > $budget) {
                $out['skipped'] += self::decodedSize($p);
                return $none;
            }
            $budget -= (int) $p->size();
            $text = $this->decodePart($m, $p, true);
            if ($type === 'text/calendar') {
                $out['calendar'] = $text;
                return $none;
            }
            return [$type === 'text/html' ? 'html' : 'text' => $text] + $none;
        }
        if (self::isFile($p)) {
            $out['attachments'][] = [
                'name' => $name !== '' ? Visible::cleanText($name)[0] : 'part-' . $p->partNumber(),
                'section' => $p->partNumber(),
                'mime_type' => $type,
                'size_bytes' => self::decodedSize($p),
                'inline' => $p->isInline(),
            ];
        }
        return $none;
    }

    /** Whether a part is text of the e-mail itself: text without a file name. */
    private static function isText(BodyStructurePart $p): bool
    {
        return (string) $p->filename() === '' && in_array(strtolower($p->contentType()), ['text/plain', 'text/html', 'text/calendar'], true);
    }

    /** Whether a part is a file of the e-mail, as body() lists them. */
    private static function isFile(BodyStructurePart $p): bool
    {
        return !self::isText($p) && ((string) $p->filename() !== '' || $p->isAttachment());
    }

    /**
     * A part of a message that was fetched (with its structure) from $folder.
     * @param bool $fileOnly refuse parts that are no file of the e-mail, such as its HTML text
     * @return array{name: string, mime: string, data: string}
     */
    public function partOf(string $folder, MessageInterface $m, string $section, int $maxBytes, bool $fileOnly = false): array
    {
        self::assertSection($section);
        $uid = $m->uid();
        $this->folder($folder)->select(); // parts are fetched by UID from the selected folder
        $structure = $m->bodyStructure();
        $p = $structure?->find($section);
        if ($p === null && $section === '1' && $structure !== null) {
            $leaves = $structure->flatten();
            $p = count($leaves) === 1 ? $leaves[0] : null;
        }
        if (!$p instanceof BodyStructurePart) {
            throw new UserError('MIME section ' . $section . ' not found in message ' . $uid);
        }
        if ($fileOnly && !self::isFile($p)) {
            throw new UserError('MIME section ' . $section . ' of message ' . $uid . ' is no attached file');
        }
        if (self::decodedSize($p) > $maxBytes) {
            throw new UserError(sprintf('Attachment is %.1f MB; the limit here is %.1f MB', self::decodedSize($p) / 1e6, $maxBytes / 1e6));
        }
        $name = $p->filename() !== null ? Visible::cleanText(Mime::decodeHeader($p->filename()))[0] : 'part-' . $section;
        return ['name' => $name, 'mime' => strtolower($p->contentType()), 'data' => $this->decodePart($m, $p, false)];
    }

    /** Whether the message carries the flag (lower case, e.g. '\\draft'); flags compare case-insensitively. */
    public static function hasFlag(MessageInterface $m, string $flag): bool
    {
        return in_array($flag, array_map('strtolower', $m->flags()), true);
    }

    /** The complete message (header + body, as a string via (string)) with its flags, e.g. to send a stored draft as is. */
    public function raw(string $folder, int $uid): MessageInterface
    {
        $this->folder($folder)->select(true);
        return $this->query($folder)->withHeaders()->withFlags()->withBody()->byUids([$uid])->first() ?? throw self::notFound($folder, $uid);
    }

    /** The size of each message in bytes; UIDs that no longer exist are left out. @return array<int, int> by UID */
    public function sizes(string $folder, array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $this->folder($folder)->select();
        $by = [];
        foreach ($this->query($folder)->withSize()->byUids($uids) as $m) {
            $by[$m->uid()] = (int) $m->size();
        }
        return $by;
    }

    /**
     * Complete messages as text, one after the other; UIDs that no longer exist are left out. They are fetched a few megabytes
     * at a time, so that many large messages never sit in memory together.
     * @param array<int, int> $sizes the messages: their sizes by UID, see sizes()
     * @return \Generator<int, string> by UID
     */
    public function raws(string $folder, array $sizes, int $bytesAtOnce = 4_000_000): \Generator
    {
        $batch = [];
        $bytes = 0;
        foreach (array_keys($sizes) as $i => $uid) {
            $batch[] = $uid;
            $bytes += $sizes[$uid];
            if ($bytes < $bytesAtOnce && $i < count($sizes) - 1) {
                continue;
            }
            foreach ($this->query($folder)->withHeaders()->withBody()->byUids($batch) as $m) {
                yield $m->uid() => (string) $m;
            }
            $batch = [];
            $bytes = 0;
        }
    }

    /** @param array<string, bool> $flags seen/flagged/answered => set or clear */
    public function setFlags(string $folder, array $uids, array $flags): void
    {
        $this->assertExist($folder, $uids);
        $this->storeFlags($uids, $flags);
    }

    /** setFlags() for messages just fetched, whose folder is still selected. */
    public function storeFlags(array $uids, array $flags): void
    {
        $conn = $this->mailbox()->connection();
        foreach ($flags as $k => $on) {
            $conn->store(['\\' . ucfirst($k)], $uids, mode: $on ? '+' : '-');
        }
    }

    public function move(string $from, array $uids, string $to): void
    {
        $target = $this->folder($to)->path(); // raw (modified UTF-7) path as the server expects it
        $this->assertExist($from, $uids);     // also selects the source folder
        $conn = $this->mailbox()->connection();
        if (in_array('MOVE', $this->capabilities(), true)) {
            $conn->move($target, $uids);
            return;
        }
        $conn->copy($target, $uids);
        $this->expungeChecked($from, $uids);
    }

    /** Permanently removes the given messages (\Deleted + UID EXPUNGE when supported). */
    public function expunge(string $folder, array $uids): void
    {
        $this->assertExist($folder, $uids);
        $this->expungeChecked($folder, $uids);
    }

    /** expunge() for UIDs already checked with assertExist(), which left $folder selected. */
    private function expungeChecked(string $folder, array $uids): void
    {
        $conn = $this->mailbox()->connection();
        $conn->store(['\\Deleted'], $uids, mode: '+');
        if (in_array('UIDPLUS', $this->capabilities(), true) && $conn instanceof ImapConnection) {
            $conn->uidExpunge($uids);
            return;
        }
        // A plain EXPUNGE removes every message marked \Deleted in the folder. Messages the user
        // marked for deletion in their mail program must not go with ours, so they are unmarked
        // for the moment and marked again afterwards.
        $others = array_values(array_diff(array_map('intval', $this->folder($folder)->messages()->deleted()->uids()->all()), $uids));
        if ($others !== []) {
            $conn->store(['\\Deleted'], $others, mode: '-');
        }
        try {
            $this->folder($folder)->expunge();
        } finally {
            if ($others !== []) {
                $conn->store(['\\Deleted'], $others, mode: '+');
            }
        }
    }

    /** Stores a message; returns the new UID when the server reports it (UIDPLUS). */
    public function append(string $folder, string $message, array $flags = []): ?int
    {
        // Not with the library's append(): it expects a UID in every answer and fails without, after the message was stored.
        $answer = (string) $this->mailbox()->connection()->append($this->folder($folder)->path(), $message, $flags);
        return preg_match('/\[APPENDUID \d+ (\d+)\]/i', $answer, $m) ? (int) $m[1] : null;
    }

    public function capabilities(): array
    {
        return array_map('strtoupper', $this->mailbox()->capabilities());
    }

    // ------------------------------------------------------------ helpers

    private function assertExist(string $folder, array $uids): void
    {
        $found = array_map('intval', $this->folder($folder)->messages()->uid($uids)->uids()->all());
        $missing = array_diff($uids, $found);
        if ($missing !== []) {
            throw new UserError('UID(s) ' . implode(', ', $missing) . ' not found in "' . $folder . '"');
        }
    }

    private static function assertSection(string $section): void
    {
        if (!preg_match('/^[1-9][0-9]*(\.[1-9][0-9]*)*$/D', $section)) {
            throw new UserError('Invalid MIME section "' . $section . '" (use the section from read_message)');
        }
    }

    private function decodePart(MessageInterface $m, BodyStructurePart $p, bool $asText): string
    {
        $raw = (string) $m->bodyPart($p->partNumber(), true);
        $data = match (strtolower((string) $p->encoding())) {
            'base64' => base64_decode(preg_replace('/\s+/', '', $raw) ?? '', false),
            'quoted-printable' => quoted_printable_decode($raw),
            default => $raw,
        };
        if ($data === false) {
            throw new UserError('Message part ' . $p->partNumber() . ' could not be decoded');
        }
        if ($asText) {
            $charset = strtoupper((string) ($p->charset() ?? 'UTF-8'));
            if ($charset !== 'UTF-8' && $charset !== 'US-ASCII') {
                $charset = self::CHARSET_ALIASES[$charset] ?? $charset;
                try {
                    $conv = @mb_convert_encoding($data, 'UTF-8', $charset);
                } catch (\ValueError) {
                    $conv = @iconv($charset, 'UTF-8//IGNORE', $data); // charsets mbstring does not know, e.g. Thai
                }
                $data = is_string($conv) ? $conv : $data;
            }
            $data = Mime::toUtf8($data);
        }
        return $data;
    }

    private static function decodedSize(BodyStructurePart $p): int
    {
        $size = (int) $p->size();
        return strtolower((string) $p->encoding()) === 'base64' ? (int) floor($size * 3 / 4) : $size;
    }

    /** @param list<object> $addrs */
    public static function fmtList(array $addrs): string
    {
        return implode(', ', array_map([self::class, 'fmt'], $addrs));
    }

    public static function fmt(?object $addr): string
    {
        if ($addr === null) {
            return '';
        }
        return Mime::display((string) $addr->name(), (string) $addr->email());
    }
}
