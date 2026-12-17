<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

/** iCalendar (RFC 5545) invitation parsing and REPLY generation (RFC 5546). */
final class Invite
{
    /** @return array|null public fields plus "_raw", "_tz", "_attendees" for building a reply */
    public static function parse(string $ics): ?array
    {
        $lines = preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]/', '', $ics) ?? '') ?: [];
        $cal = [];
        $ev = null;
        $done = false;
        $tz = [];
        $inTz = false;
        $cur = [];
        foreach ($lines as $l) {
            if ($l === 'BEGIN:VTIMEZONE') {
                $inTz = true;
                $cur = [];
            }
            if ($inTz) {
                $cur[] = $l;
                if ($l === 'END:VTIMEZONE') {
                    $tz[] = implode("\r\n", $cur);
                    $inTz = false;
                }
                continue;
            }
            if ($l === 'BEGIN:VEVENT' && !$done) {
                $ev = ['raw' => [], 'attendees' => []];
                continue;
            }
            if ($l === 'END:VEVENT' && $ev !== null) {
                $done = true;
                continue;
            }
            // A quoted parameter value may contain the colon that ends the parameters otherwise.
            if (!preg_match('/^([A-Z0-9-]+)((?:;(?:"[^"]*"|[^:])*)?):(.*)$/s', $l, $m)) {
                continue;
            }
            [, $k, $params, $v] = $m;
            if ($ev !== null && !$done) {
                if ($k === 'ATTENDEE') {
                    $ev['attendees'][] = ['email' => preg_replace('/^mailto:/i', '', $v), 'name' => self::param($params, 'CN'),
                        'status' => strtoupper(self::param($params, 'PARTSTAT') ?? 'NEEDS-ACTION')];
                    continue;
                }
                if ($k === 'DTSTART' || $k === 'DTEND') {
                    $ev['zones'][$k] ??= self::param($params, 'TZID') ?? (preg_match('/\dZ$/D', $v) ? 'UTC' : '');
                }
                $ev['raw'][$k] ??= $l;
                $ev[$k] ??= $v;
            } elseif ($ev === null) {
                $cal[$k] ??= $v;
            }
        }
        if ($ev === null || empty($ev['UID'])) {
            return null;
        }
        $unesc = fn ($s) => str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], (string) $s);
        return [
            'method' => strtoupper($cal['METHOD'] ?? ''),
            'uid' => $ev['UID'],
            'summary' => $unesc($ev['SUMMARY'] ?? ''),
            'start' => $ev['DTSTART'] ?? null,
            'end' => $ev['DTEND'] ?? null,
            ...array_filter(['start_timezone' => $ev['zones']['DTSTART'] ?? '', 'end_timezone' => $ev['zones']['DTEND'] ?? ''], fn ($z) => $z !== ''),
            'location' => $unesc($ev['LOCATION'] ?? ''),
            'organizer' => preg_replace('/^mailto:/i', '', (string) ($ev['ORGANIZER'] ?? '')),
            'sequence' => (int) ($ev['SEQUENCE'] ?? 0),
            'attendees' => $ev['attendees'],
            '_raw' => $ev['raw'],
            '_tz' => $tz,
        ];
    }

    /** Value of a property parameter, e.g. TZID; null if it is not there. */
    private static function param(string $params, string $name): ?string
    {
        // Step over whole parameters, so that text inside quotes is never taken for one.
        preg_match_all('/;([A-Z0-9-]+)=("[^"]*"|[^;"]*)/i', $params, $m, PREG_SET_ORDER);
        foreach ($m as [, $k, $v]) {
            if (strcasecmp($k, $name) === 0 && trim($v, '"') !== '') {
                return trim($v, '"');
            }
        }
        return null;
    }

    public static function public(array $i): array
    {
        return array_filter($i, fn ($k) => $k[0] !== '_', ARRAY_FILTER_USE_KEY);
    }

    /** METHOD:REPLY with the attendee's PARTSTAT (ACCEPTED, DECLINED, TENTATIVE). */
    public static function reply(array $inv, string $attendee, string $partstat, ?string $comment): string
    {
        $cn = null;
        foreach ($inv['attendees'] as $at) {
            if (strcasecmp($at['email'], $attendee) === 0) {
                $cn = $at['name'];
            }
        }
        $ics = ['BEGIN:VCALENDAR', 'PRODID:-//any-mail-mcp-php//EN', 'VERSION:2.0', 'METHOD:REPLY'];
        foreach ($inv['_tz'] as $tz) {
            $ics[] = $tz;
        }
        $ics[] = 'BEGIN:VEVENT';
        foreach (['UID', 'SEQUENCE', 'DTSTART', 'DTEND', 'DURATION', 'RECURRENCE-ID', 'SUMMARY', 'ORGANIZER'] as $k) {
            if (isset($inv['_raw'][$k])) {
                $ics[] = self::fold($inv['_raw'][$k]);
            }
        }
        $ics[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
        $ics[] = self::fold('ATTENDEE;PARTSTAT=' . $partstat . ($cn ? ';CN="' . str_replace('"', '', $cn) . '"' : '') . ':mailto:' . $attendee);
        if ($comment !== null && $comment !== '') {
            $ics[] = self::fold('COMMENT:' . str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $comment));
        }
        $ics[] = 'END:VEVENT';
        $ics[] = 'END:VCALENDAR';
        return implode("\r\n", $ics) . "\r\n";
    }

    private static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 74) {
            $cut = mb_strcut($line, 0, 74, 'UTF-8');
            $out .= $cut . "\r\n ";
            $line = substr($line, strlen($cut));
        }
        return $out . $line;
    }
}
