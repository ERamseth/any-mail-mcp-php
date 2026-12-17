<?php
declare(strict_types=1);

namespace AnyMailMcp\Setup;

use AnyMailMcp\Mail\Mime;
use AnyMailMcp\Mail\PublicProviders;

/**
 * What users of well-known providers must do before IMAP/SMTP sign-in works.
 * Matched on the e-mail domain and on the detected server names.
 */
final class ProviderHints
{
    /** pattern (matched against "<email domain> <imap host> <smtp host>") => [provider, hint, help URL] */
    private const HINTS = [
        '/\b(gmail\.com|googlemail\.com|google\.com)\b/' => ['Gmail / Google Workspace',
            'Use an app password, not your Google password. It requires 2-Step Verification. Create one under Google Account → Security → App passwords.',
            'https://myaccount.google.com/apppasswords'],
        '/\b(icloud\.com|me\.com|mac\.com)\b/' => ['iCloud Mail',
            'Use an app-specific password: Apple Account → Sign-In and Security → App-Specific Passwords. The username is your full iCloud address.',
            'https://account.apple.com'],
        '/\b(?:(?:' . PublicProviders::MICROSOFT . ')' . PublicProviders::ENDING . '|office365\.com)\b/' => ['Outlook.com / Microsoft 365',
            'Microsoft has switched off password sign-in for IMAP on personal Outlook.com accounts, and many Microsoft 365 tenants block it too. It may not work; ask your IT or use another mailbox.',
            null],
        '/\b(?:' . PublicProviders::YAHOO . ')' . PublicProviders::ENDING . '\b/' => ['Yahoo / AOL',
            'Use an app password: Account security → Generate app password.',
            'https://login.yahoo.com/account/security'],
        '/\b(?:' . PublicProviders::GMX . PublicProviders::ENDING . '|web\.de)\b/' => ['GMX / WEB.DE',
            'First switch on "POP3/IMAP access" in the webmail settings (E-Mail → Settings → POP3 & IMAP), otherwise sign-in fails.',
            null],
    ];

    /** @return list<array{provider: string, hint: string, url: ?string}> */
    public static function for(string $email, string ...$hosts): array
    {
        $haystack = strtolower(Mime::domain($email) . ' ' . implode(' ', $hosts));
        $out = [];
        foreach (self::HINTS as $pattern => [$provider, $hint, $url]) {
            if (preg_match($pattern, $haystack)) {
                $out[] = ['provider' => $provider, 'hint' => $hint, 'url' => $url];
            }
        }
        return $out;
    }

    /** All hints, for the help page. @return list<array{provider: string, hint: string, url: ?string}> */
    public static function all(): array
    {
        return array_map(fn ($h) => ['provider' => $h[0], 'hint' => $h[1], 'url' => $h[2]], array_values(self::HINTS));
    }
}
