<?php
declare(strict_types=1);

namespace AnyMailMcp\Setup;

use AnyMailMcp\Config;
use AnyMailMcp\Http;

/** Checks the hosting environment before setup. Each check: [label, status ok|warn|fail, detail]. */
final class Requirements
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function check(Config $cfg, string $base): array
    {
        $r = [];
        $r[] = ['PHP version', version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : 'fail', PHP_VERSION . ' (8.2 or newer needed)'];
        $missing = fn (array $exts) => array_values(array_filter($exts, fn ($x) => !extension_loaded($x)));
        $required = $missing(['openssl', 'mbstring', 'json', 'sodium', 'iconv']);
        $r[] = ['PHP extensions', $required === [] ? 'ok' : 'fail', $required === []
            ? 'openssl, mbstring, json, sodium, iconv'
            : 'missing: ' . implode(', ', $required) . ' (enable them in your hosting panel)'];
        $optional = $missing(['curl', 'gd', 'zip', 'dom']);
        $r[] = ['Optional extensions', $optional === [] ? 'ok' : 'warn', $optional === []
            ? 'curl, gd, zip, dom'
            : 'missing: ' . implode(', ', $optional) . ' (curl: faster autodetection, gd: shrinking photos, zip/dom: Word and Excel attachments)'];
        $r[] = ['HTTPS', Http::isHttps($cfg) ? 'ok' : (Http::isLocal() ? 'warn' : 'fail'),
            Http::isHttps($cfg) ? 'connection is encrypted' : 'Claude and ChatGPT only connect over HTTPS. Enable a certificate (e.g. Let\'s Encrypt) for this domain.'];

        try {
            $cfg->ensureDataDir();
            $probe = $cfg->dataDir . '/.write-test';
            $writable = @file_put_contents($probe, 'x') === 1;
            @unlink($probe);
        } catch (\Throwable) {
            $writable = false;
        }
        $inside = str_starts_with($cfg->dataDir, $cfg->appDir . '/');
        $r[] = ['Data folder writable', $writable ? 'ok' : 'fail', $writable ? self::shortPath($cfg) : 'PHP cannot write to ' . $cfg->dataDir . '. Make the folder writable for the web server.'];
        if ($inside) {
            $public = self::publiclyReadable($base);
            $r[] = ['Data folder protected', match ($public) { false => 'ok', true => 'fail', null => 'warn' },
                match ($public) {
                    false => 'not reachable over the web',
                    true => 'the data folder can be downloaded over the web! Your server ignores .htaccess. Move it outside the web root (see docs) before continuing.',
                    null => 'could not verify. Tip: create a folder "' . basename($cfg->appDir) . '-data" next to the app folder to keep data outside the web root.',
                }];
        } else {
            $r[] = ['Data folder protected', 'ok', 'outside the web root'];
        }
        return $r;
    }

    public static function passed(array $checks): bool
    {
        return !in_array('fail', array_column($checks, 1), true);
    }

    private static function shortPath(Config $cfg): string
    {
        return str_starts_with($cfg->dataDir, $cfg->appDir . '/') ? 'inside the app folder: ' . basename($cfg->dataDir) . '/' : $cfg->dataDir;
    }

    /** true = data/index.html is served, false = blocked, null = unknown (self-request impossible). */
    private static function publiclyReadable(string $base): ?bool
    {
        $url = $base . '/data/index.html';
        if (!function_exists('curl_init')) {
            return null;
        }
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
        $ok = curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $code === 0) {
            return null;
        }
        return $code === 200;
    }
}
