<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use Throwable;

/**
 * Whether an e-mail really comes from the address in its From line.
 *
 * Anyone can write any address there. The mailbox's own mail server checks incoming mail (SPF, DKIM, DMARC) and notes the
 * outcome in an Authentication-Results header under its own name (RFC 8601), e.g.
 *   Authentication-Results: mx.example.com; dkim=pass header.d=sender.org; dmarc=pass header.from=sender.org
 * Only notes under the name set for the mailbox count: a sender can add such headers too, under any other name.
 * This relies on the mail server writing its note on every e-mail from outside and removing forged notes under its
 * own name, as the standard asks. Notes are read from the top, where the last server put them: for each kind of
 * check, the topmost one decides.
 */
final class SenderCheck
{
    private const HEADERS = ['authentication-results', 'arc-authentication-results'];

    /**
     * Why the sender is not confirmed, or null if the mail server confirmed that the e-mail comes from $from's domain.
     * @param string $head the raw header block of the e-mail
     * @param string $from its sender, see from()
     * @param string $server the mail server's name in its notes; with a leading dot, every server of that domain
     */
    public static function problem(string $head, string $from, string $server): ?string
    {
        if ($server === '') {
            return 'no mail server name is set for the sender check of this mailbox';
        }
        $domain = strtolower(Mime::domain($from));
        $first = []; // kind of check => results in the topmost note that has it
        foreach (self::notes($head) as $note) {
            if (self::isServer($note['server'], $server)) {
                $first += $note['results'];
            }
        }
        if ($first === []) {
            return 'the mail server put no sender check on this e-mail';
        }
        $aligned = fn (?string $d) => $d !== null && str_contains($d, '.') && ($d === $domain || str_ends_with($domain, '.' . $d));
        $part = fn (?string $address) => $address === null ? null : (str_contains($address, '@') ? Mime::domain($address) : $address);
        foreach ($first['dmarc'] ?? [] as $r) {
            if ($r['result'] === 'fail') {
                return 'the mail server found that this e-mail does not come from ' . $domain;
            }
            if ($r['result'] === 'pass' && ($r['header.from'] ?? $domain) === $domain) {
                return null;
            }
        }
        foreach ($first['dkim'] ?? [] as $r) {
            if ($r['result'] === 'pass' && $aligned($r['header.d'] ?? $part($r['header.i'] ?? null))) {
                return null; // signed by the sender's domain, or the domain above it
            }
        }
        foreach ($first['spf'] ?? [] as $r) {
            if ($r['result'] === 'pass' && $aligned($part($r['smtp.mailfrom'] ?? null))) {
                return null;
            }
        }
        foreach ($first['auth'] ?? [] as $r) {
            if ($r['result'] === 'pass' && ($r['smtp.auth'] ?? '') === strtolower($from)) {
                return null; // signed in at the mail server as this address
            }
        }
        return 'the mail server did not confirm that this e-mail comes from ' . $domain;
    }

    /** The one address an e-mail claims to come from, lower case; null if there is none or more than one. */
    public static function from(string $head): ?string
    {
        if (count(self::fields($head, ['from'])) !== 1) {
            return null; // a second From line may be the one the mail server checked
        }
        try {
            $h = \ZBateson\MailMimeParser\Message::from(rtrim($head) . "\r\n\r\n", false)->getHeader('from');
            $all = Mime::addressList(Mime::headerAddresses($h), 'from');
        } catch (Throwable) {
            return null;
        }
        return count($all) === 1 ? strtolower($all[0]) : null;
    }

    /**
     * The mail server name that most of the newest e-mails in the inbox carry in their topmost note.
     * @return ?array{server: string, count: int, of: int}
     */
    public static function detect(Imap $im, int $sample = 30): ?array
    {
        $uids = array_slice($im->search('INBOX', []), -$sample);
        $seen = [];
        foreach ($im->fetchMany('INBOX', $uids, false) as $m) {
            $server = self::notes($m->head())[0]['server'] ?? '';
            if ($server !== '') {
                $seen[$server] = ($seen[$server] ?? 0) + 1;
            }
        }
        arsort($seen);
        return $seen === [] ? null : ['server' => (string) array_key_first($seen), 'count' => reset($seen), 'of' => count($uids)];
    }

    /**
     * The notes of all servers on an e-mail, topmost first.
     * @return list<array{server: string, results: array<string, list<array<string, string>>>}> results: kind of check (dkim, spf,
     *         dmarc ...) => each outcome as [result => pass|fail|..., "header.d" => ..., ...], all lower case
     */
    public static function notes(string $head): array
    {
        $out = [];
        foreach (self::fields($head, self::HEADERS) as [$name, $value]) {
            do { // comments, also nested ones
                $value = preg_replace('/\((?:[^()\\\\]|\\\\.)*\)/', ' ', $value, -1, $n) ?? '';
            } while ($n > 0);
            if ($name === 'arc-authentication-results') {
                $value = preg_replace('/^\s*i\s*=\s*\d+\s*;/', '', $value) ?? '';
            }
            $parts = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) ?: [];
            // "name [version]" comes first; a server that leaves its name out has none that could be trusted
            $server = str_contains($parts[0] ?? '', '=') ? '' : strtolower(trim((string) strtok(trim(array_shift($parts) ?? ''), " \t"), '"'));
            $results = [];
            foreach ($parts as $part) {
                if (!preg_match('~^\s*([a-z][a-z0-9-]*)(?:\s*/\s*\d+)?\s*=\s*([a-z]+)~i', $part, $m)) {
                    continue;
                }
                preg_match_all('/\b([a-z]+\.[a-z0-9_-]+)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^\s;]+)/i', $part, $props, PREG_SET_ORDER);
                $r = ['result' => strtolower($m[2])];
                foreach ($props as $p) {
                    $r[strtolower($p[1])] ??= strtolower(trim($p[2], '"'));
                }
                $results[strtolower($m[1])][] = $r;
            }
            $out[] = ['server' => $server, 'results' => $results];
        }
        return $out;
    }

    private static function isServer(string $noted, string $server): bool
    {
        $server = strtolower($server);
        return $noted !== '' && ($noted === $server || ($server[0] === '.' && str_ends_with($noted, $server)));
    }

    /**
     * Header fields with one of these names, in the order they stand in the e-mail.
     * @param list<string> $names lower case
     * @return list<array{0: string, 1: string}> name (lower case) and value on one line
     */
    private static function fields(string $head, array $names): array
    {
        $out = [];
        foreach (preg_split('/\r?\n(?![ \t])/', $head) ?: [] as $line) {
            $colon = strpos($line, ':');
            $name = $colon === false ? '' : strtolower(trim(substr($line, 0, $colon)));
            if (in_array($name, $names, true)) {
                $out[] = [$name, trim((string) preg_replace('/\r?\n[ \t]+/', ' ', substr($line, $colon + 1)))];
            }
        }
        return $out;
    }
}
