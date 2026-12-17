<?php
declare(strict_types=1);

namespace AnyMailMcp\Setup;

use AnyMailMcp\Mail\Mime;

/**
 * Finds IMAP/SMTP settings for an e-mail address, the way mail clients do:
 *   1. the domain's own autoconfig (autoconfig.<domain>, /.well-known/autoconfig)
 *   2. Thunderbird's ISPDB
 *   3. the ISPDB entry of the MX provider (Google Workspace, Microsoft 365, ...)
 *   4. SRV records (RFC 6186 / RFC 8314)
 *   5. guessing common host names and checking which ports answer
 *
 * Result: ['source' => string, 'imap' => [host, port, encryption, username], 'smtp' => [...]] or null.
 */
final class Autodetect
{
    private const ISPDB = 'https://autoconfig.thunderbird.net/v1.1/';

    /** @var list<string> */
    public array $log = [];

    public function detect(string $email): ?array
    {
        $email = strtolower(trim($email));
        $domain = Mime::domain($email);
        if (!self::validDomain($domain)) {
            return null;
        }
        $urls = [
            'autoconfig.' . $domain => 'https://autoconfig.' . $domain . '/mail/config-v1.1.xml?emailaddress=' . rawurlencode($email),
            $domain . '/.well-known/autoconfig' => 'https://' . $domain . '/.well-known/autoconfig/mail/config-v1.1.xml?emailaddress=' . rawurlencode($email),
            'Thunderbird ISPDB' => self::ISPDB . $domain,
        ];
        foreach ($urls as $source => $url) {
            if (($r = self::parseConfig($this->fetch($url), $email)) !== null) {
                return ['source' => $source] + $r;
            }
        }
        $mx = $this->mxDomain($domain);
        if ($mx !== null && $mx !== $domain) {
            if (($r = self::parseConfig($this->fetch(self::ISPDB . $mx), $email)) !== null) {
                return ['source' => 'Thunderbird ISPDB (mail provider ' . $mx . ')'] + $r;
            }
        }
        if (($r = $this->fromSrv($domain, $email)) !== null) {
            return ['source' => 'DNS SRV records'] + $r;
        }
        if (($r = $this->guess($domain, $email, $mx)) !== null) {
            return ['source' => 'common host names (guessed, please check)'] + $r;
        }
        return null;
    }

    public static function validDomain(string $d): bool
    {
        return strlen($d) <= 253 && (bool) preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $d);
    }

    /** Host name as typed in the account form (single labels such as "localhost" allowed). */
    public static function validHost(string $h): bool
    {
        return strlen($h) <= 253 && (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i', $h);
    }

    /** Parses a Thunderbird autoconfig document (clientConfig v1.1); null if it lacks IMAP or SMTP. */
    public static function parseConfig(?string $xml, string $email): ?array
    {
        if ($xml === null || !str_contains($xml, 'clientConfig')) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($prev);
        if ($doc === false || !isset($doc->emailProvider)) {
            return null;
        }
        $p = $doc->emailProvider;
        $pick = function (iterable $servers, string $type) use ($email): ?array {
            $best = null;
            foreach ($servers as $s) {
                if ((string) $s['type'] !== $type) {
                    continue;
                }
                $enc = match (strtoupper((string) $s->socketType)) { 'SSL' => 'ssl', 'STARTTLS' => 'starttls', default => 'none' };
                $c = ['host' => strtolower((string) $s->hostname), 'port' => (int) $s->port, 'encryption' => $enc,
                    'username' => self::username((string) $s->username, $email)];
                if (!self::validDomain($c['host']) || $c['port'] < 1) {
                    continue;
                }
                // Prefer implicit TLS, then STARTTLS; never pick plain text when something better exists.
                $rank = ['ssl' => 0, 'starttls' => 1, 'none' => 2][$enc];
                if ($best === null || $rank < $best[0]) {
                    $best = [$rank, $c];
                }
            }
            return $best[1] ?? null;
        };
        $imap = $pick($p->incomingServer, 'imap');
        $smtp = $pick($p->outgoingServer, 'smtp');
        return $imap && $smtp ? ['imap' => $imap, 'smtp' => $smtp] : null;
    }

    private static function username(string $pattern, string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);
        $u = strtr($pattern, ['%EMAILADDRESS%' => $email, '%EMAILLOCALPART%' => $local, '%EMAILDOMAIN%' => $domain]);
        return $u === '' || str_contains($u, '%') ? $email : $u;
    }

    /** Registrable domain of the first MX host, e.g. "google.com" for aspmx.l.google.com. */
    private function mxDomain(string $domain): ?string
    {
        $hosts = [];
        $weights = [];
        if (!function_exists('getmxrr') || !@getmxrr($domain, $hosts, $weights) || $hosts === []) {
            $this->log[] = 'no MX records';
            return null;
        }
        array_multisort($weights, $hosts);
        $host = strtolower(rtrim($hosts[0], '.'));
        $this->log[] = 'MX: ' . $host;
        $labels = explode('.', $host);
        $n = count($labels);
        if ($n < 2) {
            return null;
        }
        // Two-label suffixes like co.uk need three labels.
        $take = (strlen($labels[$n - 2]) <= 3 && strlen($labels[$n - 1]) === 2 && $n >= 3) ? 3 : 2;
        return implode('.', array_slice($labels, -$take));
    }

    private function fromSrv(string $domain, string $email): ?array
    {
        if (!function_exists('dns_get_record')) {
            return null;
        }
        $srv = function (string $name, string $enc) {
            $recs = @dns_get_record($name, DNS_SRV) ?: [];
            usort($recs, fn ($a, $b) => [$a['pri'], -$a['weight']] <=> [$b['pri'], -$b['weight']]);
            foreach ($recs as $r) {
                $t = strtolower(rtrim((string) $r['target'], '.'));
                if ($t !== '' && $t !== '.' && self::validDomain($t)) {
                    return ['host' => $t, 'port' => (int) $r['port'], 'encryption' => $enc];
                }
            }
            return null;
        };
        $imap = $srv('_imaps._tcp.' . $domain, 'ssl') ?? $srv('_imap._tcp.' . $domain, 'starttls');
        $smtp = $srv('_submissions._tcp.' . $domain, 'ssl') ?? $srv('_submission._tcp.' . $domain, 'starttls');
        if ($imap === null || $smtp === null) {
            return null;
        }
        return ['imap' => $imap + ['username' => $email], 'smtp' => $smtp + ['username' => $email]];
    }

    private function guess(string $domain, string $email, ?string $mx): ?array
    {
        $hosts = ['imap' => ['imap.' . $domain, 'mail.' . $domain], 'smtp' => ['smtp.' . $domain, 'mail.' . $domain]];
        $ports = ['imap' => [[993, 'ssl'], [143, 'starttls']], 'smtp' => [[465, 'ssl'], [587, 'starttls']]];
        $out = [];
        foreach (['imap', 'smtp'] as $k) {
            foreach ($hosts[$k] as $h) {
                if (gethostbyname($h) === $h) {
                    continue;
                }
                foreach ($ports[$k] as [$port, $enc]) {
                    if ($this->open($h, $port)) {
                        $out[$k] = ['host' => $h, 'port' => $port, 'encryption' => $enc, 'username' => $email];
                        continue 3;
                    }
                }
            }
        }
        return isset($out['imap'], $out['smtp']) ? $out : null;
    }

    private function open(string $host, int $port): bool
    {
        $s = @fsockopen($host, $port, $errno, $errstr, 3);
        if ($s === false) {
            return false;
        }
        fclose($s);
        return true;
    }

    private function fetch(string $url): ?string
    {
        $ctx = stream_context_create([
            'http' => ['timeout' => 5, 'follow_location' => 1, 'max_redirects' => 3, 'ignore_errors' => true,
                'header' => "User-Agent: any-mail-mcp-php autoconfig\r\nAccept: application/xml, text/xml\r\n"],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'any-mail-mcp-php autoconfig']);
            $body = curl_exec($c);
            $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $this->log[] = $url . ' → ' . ($body === false ? 'unreachable' : $code);
            return is_string($body) && $code === 200 && strlen($body) < 200_000 ? $body : null;
        }
        if (!ini_get('allow_url_fopen')) {
            $this->log[] = 'cannot fetch ' . $url . ' (no curl, allow_url_fopen off)';
            return null;
        }
        $body = @file_get_contents($url, false, $ctx, 0, 200_000);
        $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $status = (int) (explode(' ', (string) ($headers[0] ?? ''))[1] ?? 0);
        $this->log[] = $url . ' → ' . ($body === false ? 'unreachable' : $status);
        return $body !== false && $status === 200 ? $body : null;
    }
}
