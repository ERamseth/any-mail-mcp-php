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
 *   signature    [text, html, images => [key => file], images_mode => embed|link]
 *   plain_text   true, the default ("Extra plain text protection"): e-mails and drafts written here have no HTML version (see
 *                Outbox::compose), and the AI gets text only – no raw HTML or files, attachments only from confirmed
 *                trusted senders (see MailService::getAttachment, Mail\SenderCheck). One switch for both: what the AI
 *                may not read as HTML must not leave the mailbox as HTML either, quoted in a reply to another mailbox.
 *   safety       [approval: new|always|never, trusted: [address or @domain], max_per_hour, max_bulk]   see SendGuard
 *                auth_server: the mail server's name in its Authentication-Results headers   see Mail\SenderCheck
 *   agent        [address, instructors, copies, phrase (encrypted), smtp_username, smtp_password (encrypted), instructed_only]
 *                instructions by e-mail for an AI agent, see Mail\Instructions
 */
final class Account
{
    public const PERMISSIONS = ['send', 'move', 'delete', 'folders'];

    /** What each permission allows, for error messages. */
    private const ACTIONS = ['send' => 'Sending', 'move' => 'Moving messages', 'delete' => 'Deleting messages', 'folders' => 'Folder management'];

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
        $agent = (array) ($a['agent'] ?? []);
        $address = strtolower(trim((string) ($agent['address'] ?? '')));
        $address = self::plainAddress($address) && $address !== $email ? $address : '';
        // Full addresses only: a whole domain of instructors would make the phrase the only lock.
        $addresses = fn (mixed $list) => array_values(array_unique(array_filter(
            array_map(fn ($t) => strtolower(trim((string) $t)), (array) $list),
            fn ($t) => self::plainAddress($t) && $t !== $email && $t !== $address,
        )));
        $instructors = $addresses($agent['instructors'] ?? []);
        $authServer = strtolower(trim((string) ($a['safety']['auth_server'] ?? '')));
        return [
            'email' => $email,
            'name' => (string) ($a['name'] ?? ''),
            'language' => in_array($a['language'] ?? null, array_keys(I18n::LANGUAGES), true) ? $a['language'] : 'en',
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
            'plain_text' => is_bool($a['plain_text'] ?? null) ? $a['plain_text'] : true, // protected unless switched off
            'safety' => [
                'approval' => in_array($a['safety']['approval'] ?? null, Mail\SendGuard::MODES, true) ? $a['safety']['approval'] : 'new',
                'trusted' => array_values(array_unique(array_filter(array_map(
                    fn ($t) => strtolower(trim((string) $t)),
                    (array) ($a['safety']['trusted'] ?? []),
                ), fn ($t) => preg_match('/^(@?[a-z0-9.-]+\.[a-z]{2,}|[^@\s]+@[a-z0-9.-]+\.[a-z]{2,})$/', $t) === 1))),
                'max_per_hour' => max(1, min(500, (int) ($a['safety']['max_per_hour'] ?? 20))),
                'max_bulk' => max(1, min(1000, (int) ($a['safety']['max_bulk'] ?? 50))),
                'auth_server' => preg_match('/^\.?[a-z0-9]([a-z0-9.-]{0,250}[a-z0-9])?$/D', $authServer) === 1 ? $authServer : '',
            ],
            'signature' => [
                'text' => self::str($a['signature']['text'] ?? null),
                'html' => self::str($a['signature']['html'] ?? null),
                'variants' => array_values(array_filter(array_map(
                    fn ($v) => is_array($v) ? array_filter(['text' => self::str($v['text'] ?? null), 'html' => self::str($v['html'] ?? null)]) : [],
                    (array) ($a['signature']['variants'] ?? []),
                ))),
                'images' => array_map('strval', (array) ($a['signature']['images'] ?? [])),
                'images_mode' => ($a['signature']['images_mode'] ?? 'embed') === 'link' ? 'link' : 'embed',
            ],
            'agent' => [
                'address' => $address,
                'instructors' => $instructors,
                'copies' => array_values(array_intersect($addresses($agent['copies'] ?? []), $instructors)),
                'phrase' => (string) ($agent['phrase'] ?? ''),
                'smtp_username' => trim((string) ($agent['smtp_username'] ?? '')),
                'smtp_password' => (string) ($agent['smtp_password'] ?? ''),
                'instructed_only' => ($agent['instructed_only'] ?? false) === true,
            ],
        ];
    }

    /**
     * Whether an address counts as trusted for this mailbox: listed under the safety rules, itself or its domain, or one of
     * the instructors of its instruction channel (see Mail\Instructions). Nobody is trusted without being listed, the
     * mailbox's own domain included.
     * A domain only counts for a plain address: routing in the part before the @ ("x%evil.com@",
     * "evil.com!x@", "\"x@evil.com\"@") can make the mail server pass the e-mail on to another domain.
     */
    public static function trusts(array $acc, string $address): bool
    {
        $address = strtolower($address);
        if (self::routed($address)) {
            return false;
        }
        if (Mail\Instructions::isInstructor($acc, $address)) {
            return true;
        }
        $domain = Mail\Mime::domain($address);
        foreach ($acc['safety']['trusted'] as $t) {
            if ($t === $address || ltrim($t, '@') === $domain) {
                return true;
            }
        }
        return false;
    }

    /** Copy of the account with decrypted server passwords and phrase, for connecting and checking instructions. */
    public static function withSecrets(array $a, Crypto $crypto): array
    {
        foreach (['imap', 'smtp'] as $k) {
            $a[$k]['password'] = $crypto->decrypt($a[$k]['password']);
        }
        foreach (['phrase', 'smtp_password'] as $k) {
            $a['agent'][$k] = $crypto->decrypt($a['agent'][$k]);
        }
        return $a;
    }

    /** A single valid address without routing in the part before the @. */
    private static function plainAddress(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false && !self::routed($address);
    }

    /** Whether an address has no single @, or routing in the part before it (see trusts()). */
    public static function routed(string $address): bool
    {
        return substr_count($address, '@') !== 1 || strpbrk($address, '%!"\\') !== false;
    }

    public static function requirePermission(array $a, string $permission): void
    {
        if (empty($a['permissions'][$permission])) {
            throw new UserError(sprintf(
                '%s is not allowed for %s. The administrator can enable the "%s" permission for this account.',
                self::ACTIONS[$permission], $a['email'], $permission,
            ));
        }
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
