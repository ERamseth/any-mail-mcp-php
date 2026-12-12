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
            if (!preg_match('/^([A-Z0-9-]+)((?:;[^:]*)?):(.*)$/s', $l, $m)) {
                continue;
            }
            [, $k, $params, $v] = $m;
            if ($ev !== null && !$done) {
                if ($k === 'ATTENDEE') {
                    preg_match('/PARTSTAT=([A-Z-]+)/i', $params, $ps);
                    preg_match('/CN="?([^";:]+)"?/i', $params, $cn);
                    $ev['attendees'][] = ['email' => preg_replace('/^mailto:/i', '', $v), 'name' => $cn[1] ?? null,
                        'status' => strtoupper($ps[1] ?? 'NEEDS-ACTION')];
                    continue;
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
            'location' => $unesc($ev['LOCATION'] ?? ''),
            'organizer' => preg_replace('/^mailto:/i', '', (string) ($ev['ORGANIZER'] ?? '')),
            'sequence' => (int) ($ev['SEQUENCE'] ?? 0),
            'attendees' => $ev['attendees'],
            '_raw' => $ev['raw'],
            '_tz' => $tz,
        ];
    }

    public static function public(?array $i): ?array
    {
        return $i === null ? null : array_filter($i, fn ($k) => $k[0] !== '_', ARRAY_FILTER_USE_KEY);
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
