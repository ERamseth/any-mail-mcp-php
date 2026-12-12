<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * Account record as stored in config (all keys optional except email and servers):
 *
 *   email        'info@example.com'
 *   name         display name for From:
 *   language     'en' | 'de'  (texts the server writes into mails, e.g. invite replies)
 *   imap         [host, port, encryption: ssl|starttls|none, username, password, validate_cert]
 *   smtp         [host, port, encryption: ssl|starttls|none, username, password, validate_cert]
 *   folders      [sent, drafts, trash]   null = detect (SPECIAL-USE flags, then common names)
 *   permissions  [send, move, delete, folders]   all false by default; drafts and flags are always allowed
 *   signature    [text, html, images => [key => file], images_mode => link|embed]
 */
final class Account
{
    public const PERMISSIONS = ['send', 'move', 'delete', 'folders'];

    public static function normalize(array $a): array
    {
        $email = strtolower(trim((string) ($a['email'] ?? '')));
        $server = static function (array $s, int $port, string $enc) use ($email): array {
            return [
                'host' => strtolower(trim((string) ($s['host'] ?? ''))),
                'port' => (int) ($s['port'] ?? $port),
                'encryption' => in_array($s['encryption'] ?? null, ['ssl', 'starttls', 'none'], true) ? $s['encryption'] : $enc,
                'username' => (string) ($s['username'] ?? $email),
                'password' => (string) ($s['password'] ?? ''),
                'validate_cert' => (bool) ($s['validate_cert'] ?? true),
            ];
        };
        $perm = (array) ($a['permissions'] ?? []);
        return [
            'email' => $email,
            'name' => (string) ($a['name'] ?? ''),
            'language' => in_array($a['language'] ?? 'en', I18n::LANGUAGES, true) ? $a['language'] : 'en',
            'imap' => $server((array) ($a['imap'] ?? []), 993, 'ssl'),
            'smtp' => $server((array) ($a['smtp'] ?? []), 587, 'starttls'),
            'folders' => [
                'sent' => self::str($a['folders']['sent'] ?? null),
                'drafts' => self::str($a['folders']['drafts'] ?? null),
                'trash' => self::str($a['folders']['trash'] ?? null),
            ],
            'permissions' => array_combine(self::PERMISSIONS, array_map(fn ($p) => (bool) ($perm[$p] ?? false), self::PERMISSIONS)),
            'save_sent' => is_bool($a['save_sent'] ?? null) ? $a['save_sent']
                // These providers file messages sent over SMTP into Sent themselves; appending would duplicate them.
                : !preg_match('/(^|\.)(gmail\.com|googlemail\.com|office365\.com|outlook\.com)$/', strtolower((string) ($a['smtp']['host'] ?? ''))),
            'signature' => [
                'text' => self::str($a['signature']['text'] ?? null),
                'html' => self::str($a['signature']['html'] ?? null),
                'variants' => array_values(array_filter(array_map(
                    fn ($v) => is_array($v) ? array_filter(['text' => self::str($v['text'] ?? null), 'html' => self::str($v['html'] ?? null)]) : [],
                    (array) ($a['signature']['variants'] ?? []),
                ))),
                'images' => array_map('strval', (array) ($a['signature']['images'] ?? [])),
                'images_mode' => ($a['signature']['images_mode'] ?? 'link') === 'embed' ? 'embed' : 'link',
            ],
        ];
    }

    /** Copy of the account with decrypted server passwords, for connecting. */
    public static function withSecrets(array $a, Crypto $crypto): array
    {
        foreach (['imap', 'smtp'] as $k) {
            $a[$k]['password'] = $crypto->decrypt($a[$k]['password']);
        }
        return $a;
    }

    public static function requirePermission(array $a, string $permission, string $what): void
    {
        if (empty($a['permissions'][$permission])) {
            throw new UserError(sprintf(
                '%s is not allowed for %s. The administrator can enable the "%s" permission for this account.',
                $what, $a['email'], $permission,
            ));
        }
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
