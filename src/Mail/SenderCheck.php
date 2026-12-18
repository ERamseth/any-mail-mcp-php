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
 *
 * Some servers leave their name out there and write it only in the sealed copy of the note (ARC-Authentication-Results).
 * Sealed copies are passed on by every server as they are, so one further down may be the sender's own: a sealed copy
 * counts only when the server wrote no note under its name, and then only the topmost of all sealed copies. Even that
 * one may be the sender's: a server adds no sealed copy to an e-mail that arrives with a broken seal (RFC 8617, 5.1),
 * and a sender can break one on purpose. So the note without a name, which such a server puts on top of all others,
 * has to confirm the sender as well.
 */
final class SenderCheck
{
    private const HEADERS = ['authentication-results', 'arc-authentication-results'];
    private const QUOTED = '"(?:[^"\\\\]|\\\\.)*"';

    /**
     * Why the sender is not confirmed, or null if the mail server confirmed that the e-mail comes from $from's domain.
     * @param string $head the raw header block of the e-mail
     * @param string $from its sender in lower case, see from()
     * @param string $server the mail server's name in its notes, lower case; with a leading dot, every server of that domain
     */
    public static function problem(string $head, string $from, string $server): ?string
    {
        if ($server === '') {
            return 'no mail server name is set for the sender check of this mailbox';
        }
        $notes = self::notes($head);
        $mine = fn (array $note) => self::isServer($note['server'], $server);
        $plain = array_values(array_filter($notes, fn ($n) => !$n['sealed']));
        $used = array_values(array_filter($plain, $mine));
        if ($used !== []) {
            return self::unconfirmed($used, $from);
        }
        // The name is in the sealed copy only: the topmost one, together with the topmost note, which has no name then.
        $sealed = array_values(array_filter($notes, fn ($n) => $n['sealed']))[0] ?? null;
        if ($sealed === null || !$mine($sealed) || ($plain[0]['server'] ?? null) !== '') {
            return 'the mail server put no sender check on this e-mail';
        }
        return self::unconfirmed([$sealed], $from) ?? self::unconfirmed([$plain[0]], $from);
    }

    /**
     * Why these notes of the mail server do not confirm the sender, or null if they do.
     * @param non-empty-list<array{unclear: bool, results: array<string, list<array<string, string>>>}> $used topmost first
     */
    private static function unconfirmed(array $used, string $from): ?string
    {
        $domain = Mime::domain($from);
        $first = []; // kind of check => results in the topmost note that has it
        foreach ($used as $note) {
            if ($note['unclear']) {
                return 'the sender check that the mail server put on this e-mail cannot be read for certain';
            }
            $first += $note['results'];
        }
        $aligned = fn (string $d) => str_contains($d, '.') && ($d === $domain || str_ends_with($domain, '.' . $d));
        $part = fn (string $address) => str_contains($address, '@') ? Mime::domain($address) : $address;
        $dmarc = $first['dmarc'] ?? [];
        if (in_array('fail', array_column($dmarc, 'result'), true)) {
            return 'the mail server found that this e-mail does not come from ' . $domain;
        }
        foreach ($dmarc as $r) {
            if ($r['result'] === 'pass' && ($r['header.from'] ?? '') === $domain) {
                return null; // the server must name the domain it checked: it may read a crooked From line differently than from()
            }
        }
        foreach ($first['dkim'] ?? [] as $r) {
            if ($r['result'] === 'pass' && $aligned($r['header.d'] ?? $part($r['header.i'] ?? ''))) {
                return null; // signed by the sender's domain, or the domain above it
            }
        }
        foreach ($first['spf'] ?? [] as $r) {
            if ($r['result'] === 'pass' && $aligned($part($r['smtp.mailfrom'] ?? ''))) {
                return null;
            }
        }
        // Only in the topmost note: a server writes this one alone, for e-mail handed in by its own users, so
        // on e-mail from outside a note with it further down would be the sender's.
        foreach ($used[0]['results']['auth'] ?? [] as $r) {
            if ($r['result'] === 'pass' && ($r['smtp.auth'] ?? '') === $from) {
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
     * The mail server name that most of the newest e-mails in the inbox carry in their topmost note with a name.
     * @return ?array{server: string, count: int, of: int}
     */
    public static function detect(Imap $im, int $sample = 30): ?array
    {
        $uids = array_slice($im->search('INBOX', []), 0, $sample); // newest first
        $seen = [];
        foreach ($im->fetchMany('INBOX', $uids, false) as $m) {
            $server = array_values(array_filter(array_column(self::notes($m->head()), 'server')))[0] ?? null;
            if ($server !== null) {
                $seen[$server] = ($seen[$server] ?? 0) + 1;
            }
        }
        arsort($seen);
        return $seen === [] ? null : ['server' => (string) array_key_first($seen), 'count' => reset($seen), 'of' => count($uids)];
    }

    /**
     * The notes of all servers on an e-mail, topmost first.
     * @return list<array{server: string, sealed: bool, unclear: bool, results: array<string, list<array<string, string>>>}>
     *         server: '' if the note names none; sealed: an ARC copy; unclear: see below; results: kind of check (dkim, spf,
     *         dmarc ...) => each outcome as [result => pass|fail|..., "header.d" => ..., ...], all lower case
     */
    public static function notes(string $head): array
    {
        $out = [];
        foreach (self::fields($head, self::HEADERS) as [$name, $value]) {
            // A server repeats text of the sender in its comments (the address it checked, say), so that text must not
            // be able to end a comment and go on as a result: quoted text in a comment belongs to it, brackets and all.
            // One pass, as senders write such headers too, as long as they like.
            $value = preg_replace('/' . self::QUOTED . '(*SKIP)(*F)|\((?:[^()\\\\"]++|\\\\.|' . self::QUOTED . '|(?R))*+\)/s', ' ', $value) ?? '(';
            $sealed = $name === 'arc-authentication-results';
            if ($sealed) {
                $value = preg_replace('/^\s*i\s*=\s*\d+\s*;/', '', $value) ?? '';
            }
            $parts = preg_split('/' . self::QUOTED . '(*SKIP)(*F)|;/', $value) ?: []; // at each ; outside of quotes
            // "name [version]" comes first; a server that leaves its name out has none that could be trusted
            $server = preg_match('/^\s*("?)([a-z0-9._-]+)\1(?:\s+\d+)?\s*$/iD', $parts[0] ?? '', $m) ? strtolower($m[2]) : '';
            $results = [];
            foreach ($parts as $part) {
                // "kind=result", then properties, each a word of its own
                if (!preg_match('~^\s*([a-z][a-z0-9-]*)(?:\s*/\s*\d+)?\s*=\s*([a-z]+)(?=\s|$)(.*)$~isD', $part, $m)) {
                    continue;
                }
                preg_match_all('/(?<=\s)([a-z]+\.[a-z0-9_-]+)=((?:' . self::QUOTED . '|[^\s"])*+)(?=\s|$)/i', $m[3], $props, PREG_SET_ORDER);
                $r = ['result' => strtolower($m[2])];
                foreach ($props as $p) {
                    // In full, up to the next space: of "x@trusted.org"@evil.test the domain is the last one.
                    $whole = preg_match('/^' . self::QUOTED . '$/D', $p[2]) ? stripslashes(substr($p[2], 1, -1)) : $p[2];
                    $r[strtolower($p[1])] ??= strtolower(trim($whole, '<>'));
                }
                $results[strtolower($m[1])][] = $r;
            }
            // A bracket that is left over is a comment that did not end where the server meant it to.
            $out[] = ['server' => $server, 'sealed' => $sealed, 'unclear' => strpbrk((string) preg_replace('/' . self::QUOTED . '/', '', $value), '()') !== false, 'results' => $results];
        }
        return $out;
    }

    private static function isServer(string $noted, string $server): bool
    {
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
        foreach (Mime::headerLines($head) as $line) {
            $colon = strpos($line, ':');
            $name = $colon === false ? '' : strtolower(trim(substr($line, 0, $colon)));
            if (in_array($name, $names, true)) {
                $out[] = [$name, trim((string) preg_replace('/\r?\n[ \t]+/', ' ', substr($line, $colon + 1)))];
            }
        }
        return $out;
    }
}
