<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * People who use this installation, stored in config under "users":
 *
 *   id => [
 *     name, login (e-mail, lower case), role: admin|user,
 *     password_hash  null until the invitation was accepted
 *     invite_hash, invite_exp   one-time invitation link (sha256 of the token)
 *     mailboxes      list of mailbox addresses this person may use through Claude/ChatGPT
 *     signatures     [mailbox => [text, html]]  personal signature per mailbox (falls back to the mailbox signature)
 *     created
 *   ]
 *
 * Admins manage mailboxes, people and settings; everyone (admins too) uses only the mailboxes assigned to them.
 */
final class Users
{
    public const ROLES = ['admin', 'user'];
    public const INVITE_TTL = 7 * 86400;
    /** Login of the account created from a pre-1.0 single admin password. */
    public const LEGACY_ADMIN = 'admin';

    public function __construct(private readonly Config $cfg)
    {
    }

    /** @return array<string, array> id => normalized user, with its id (PHP turns all-digit keys of older installations into ints) */
    public function all(): array
    {
        $out = [];
        foreach ((array) $this->cfg->get('users', []) as $id => $u) {
            if (is_array($u)) {
                $out[$id] = ['id' => (string) $id] + self::normalize($u);
            }
        }
        uasort($out, fn ($a, $b) => [$a['role'] !== 'admin', strtolower($a['name'])] <=> [$b['role'] !== 'admin', strtolower($b['name'])]);
        return $out;
    }

    public function get(?string $id): ?array
    {
        return $id === null ? null : ($this->all()[$id] ?? null);
    }

    public function idByLogin(string $login): ?string
    {
        $login = strtolower(trim($login));
        foreach ($this->all() as $u) {
            if ($login !== '' && $u['login'] === $login) {
                return $u['id'];
            }
        }
        return null;
    }

    /** id of the user if login and password match, else null (constant-time-ish: always runs one password_verify). */
    public function verify(string $login, string $password): ?string
    {
        $id = $this->idByLogin($login);
        $hash = $id !== null ? $this->get($id)['password_hash'] : null;
        if ($hash === null) {
            password_hash($password, PASSWORD_DEFAULT); // same cost as a real check, so unknown logins are not faster
            return null;
        }
        return password_verify($password, $hash) ? $id : null;
    }

    public static function passwordProblem(string $pw, string $repeat): ?string
    {
        return match (true) {
            mb_strlen($pw) < 12 => 'The password needs at least 12 characters.',
            $pw !== $repeat => 'The two passwords differ.',
            default => null,
        };
    }

    public static function loginProblem(string $login): ?string
    {
        return filter_var($login, FILTER_VALIDATE_EMAIL) || $login === self::LEGACY_ADMIN ? null : 'Please enter a valid e-mail address.';
    }

    /** The person a stored record (token, session, client grant) belongs to; old records without one belong to the first admin. */
    public static function ownerOf(array $record): string
    {
        return (string) ($record['user'] ?? self::LEGACY_ADMIN);
    }

    /** Creates a person; returns [id, invite token] (token null when a password is given). */
    public function create(string $name, string $login, string $role, array $mailboxes, ?string $password = null): array
    {
        $login = strtolower(trim($login));
        if ($this->idByLogin($login) !== null) {
            throw new UserError($login . ' already has an account.');
        }
        // Never all digits: PHP would turn such an array key into an int.
        $id = 'u' . bin2hex(random_bytes(6));
        $user = ['name' => trim($name) ?: $login, 'login' => $login, 'role' => in_array($role, self::ROLES, true) ? $role : 'user',
            'password_hash' => $password !== null ? password_hash($password, PASSWORD_DEFAULT) : null,
            'mailboxes' => array_values(array_unique($mailboxes)), 'signatures' => [], 'created' => time()];
        $token = null;
        if ($password === null) {
            [$token, $invite] = self::invite();
            $user = $invite + $user;
        }
        $this->cfg->update(function (array &$d) use ($id, $user): void {
            $d['users'][$id] = $user;
        });
        return [$id, $token];
    }

    /** New one-time link to set a (new) password; the old password keeps working until it is used. */
    public function newInvite(string $id): string
    {
        [$token, $invite] = self::invite();
        $this->change($id, fn (array &$u) => $u = array_replace($u, $invite));
        return $token;
    }

    /** @return array{0: string, 1: array{invite_hash: string, invite_exp: int}} a new invitation token and the fields to store for it */
    private static function invite(): array
    {
        $token = bin2hex(random_bytes(24));
        return [$token, ['invite_hash' => hash('sha256', $token), 'invite_exp' => time() + self::INVITE_TTL]];
    }

    public function idByInvite(string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        foreach ($this->all() as $u) {
            if ($u['invite_hash'] !== null && hash_equals($u['invite_hash'], $hash) && $u['invite_exp'] > time()) {
                return $u['id'];
            }
        }
        return null;
    }

    /** Also signs the person out everywhere: whoever knew the old password loses access. */
    public function setPassword(string $id, string $password): void
    {
        $this->change($id, function (array &$u) use ($password): void {
            $u['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $u['invite_hash'] = $u['invite_exp'] = null;
        });
        $this->signOut($id);
    }

    /** Ends every browser session and app sign-in of a person and deletes their access tokens. */
    private function signOut(string $id): void
    {
        Admin\Session::forConfig($this->cfg)->endAll($id);
        OAuth::forConfig($this->cfg)->revokeUser($id);
    }

    /** @param array{name?: string, login?: string, role?: string, mailboxes?: list<string>} $fields */
    public function update(string $id, array $fields): void
    {
        if (isset($fields['login'])) {
            $fields['login'] = strtolower(trim($fields['login']));
            $other = $this->idByLogin($fields['login']);
            if ($other !== null && $other !== $id) {
                throw new UserError($fields['login'] . ' already has an account.');
            }
        }
        if (isset($fields['role']) && $fields['role'] !== 'admin' && $this->isLastAdmin($id)) {
            throw new UserError('At least one admin is needed.');
        }
        if (isset($fields['mailboxes'])) {
            $fields['mailboxes'] = array_values(array_unique($fields['mailboxes']));
        }
        $this->change($id, fn (array &$u) => $u = array_replace($u, $fields));
    }

    /** Personal signature of a person for one mailbox; null text and html removes it. */
    public function setSignature(string $id, string $mailbox, ?string $text, ?string $html): void
    {
        $this->change($id, function (array &$u) use ($mailbox, $text, $html): void {
            if ($text === null && $html === null) {
                unset($u['signatures'][$mailbox]);
            } else {
                $u['signatures'][$mailbox] = ['text' => $text, 'html' => $html];
            }
        });
    }

    /** Removes a person and ends all their access. */
    public function remove(string $id): void
    {
        if ($this->isLastAdmin($id)) {
            throw new UserError('At least one admin is needed.');
        }
        $this->cfg->update(function (array &$d) use ($id): void {
            unset($d['users'][$id]);
        });
        $this->signOut($id);
    }

    /** Gives (or takes away) one mailbox to/from a set of people. */
    public function setMailboxUsers(string $mailbox, array $ids): void
    {
        $this->cfg->update(function (array &$d) use ($mailbox, $ids): void {
            foreach ($d['users'] ?? [] as $id => $u) {
                $list = (array) ($u['mailboxes'] ?? []);
                if (!in_array((string) $id, $ids, true)) {
                    $d['users'][$id]['mailboxes'] = array_values(array_diff($list, [$mailbox]));
                    unset($d['users'][$id]['signatures'][$mailbox]);
                } elseif (!in_array($mailbox, $list, true)) {
                    $d['users'][$id]['mailboxes'] = [...$list, $mailbox];
                }
            }
        });
    }

    /** Removes a mailbox from the settings and from everyone's access (no mail is deleted). */
    public function removeMailbox(string $mailbox): void
    {
        $this->cfg->updateAccount($mailbox, fn () => null);
        $this->setMailboxUsers($mailbox, []);
    }

    /** @return list<string> ids of the people who may use a mailbox */
    public function usersOf(string $mailbox): array
    {
        return array_column(array_filter($this->all(), fn ($u) => in_array($mailbox, $u['mailboxes'], true)), 'id');
    }

    /**
     * The mailboxes a person may use, out of $accounts (keyed by e-mail).
     * @param array<string, array> $accounts
     * @return array<string, array>
     */
    public static function accountsFor(array $user, array $accounts): array
    {
        return array_intersect_key($accounts, array_flip($user['mailboxes'] ?? []));
    }

    /** @return list<string> mailboxes a person may use (only those that still exist) */
    public function mailboxesOf(array $user): array
    {
        return array_values(array_intersect($user['mailboxes'], array_keys($this->cfg->accounts())));
    }

    public function isLastAdmin(string $id): bool
    {
        return array_column(array_filter($this->all(), fn ($u) => $u['role'] === 'admin'), 'id') === [$id];
    }

    /** Turns the single admin password of older installations into an admin account with access to every mailbox. */
    public function migrateLegacy(): void
    {
        $hash = $this->cfg->get('admin_password_hash');
        if (!is_string($hash) || $hash === '' || $this->cfg->get('users', []) !== []) {
            return;
        }
        $this->cfg->set('users', [self::LEGACY_ADMIN => [
            'name' => 'Admin', 'login' => self::LEGACY_ADMIN, 'role' => 'admin', 'password_hash' => $hash,
            'mailboxes' => array_keys($this->cfg->accounts()), 'signatures' => [], 'created' => time(),
        ]]);
        $this->cfg->set('admin_password_hash', null);
        $this->cfg->save();
    }

    /** Changes and saves one person as stored now (see Config::update). @param callable(array &$user): mixed $fn */
    private function change(string $id, callable $fn): void
    {
        $this->cfg->update(function (array &$d) use ($id, $fn): void {
            if (!isset($d['users'][$id])) {
                throw new UserError('Unknown person.');
            }
            $u = self::normalize($d['users'][$id]);
            $fn($u);
            $d['users'][$id] = $u;
        });
    }

    private static function normalize(array $u): array
    {
        $sigs = [];
        foreach ((array) ($u['signatures'] ?? []) as $mb => $s) {
            if (is_array($s)) {
                $sigs[(string) $mb] = ['text' => is_string($s['text'] ?? null) && $s['text'] !== '' ? $s['text'] : null,
                    'html' => is_string($s['html'] ?? null) && $s['html'] !== '' ? $s['html'] : null];
            }
        }
        return [
            'name' => (string) ($u['name'] ?? ''),
            'login' => strtolower((string) ($u['login'] ?? '')),
            'role' => in_array($u['role'] ?? null, self::ROLES, true) ? $u['role'] : 'user',
            'password_hash' => is_string($u['password_hash'] ?? null) ? $u['password_hash'] : null,
            'invite_hash' => is_string($u['invite_hash'] ?? null) ? $u['invite_hash'] : null,
            'invite_exp' => (int) ($u['invite_exp'] ?? 0),
            'mailboxes' => array_values(array_map('strtolower', array_filter((array) ($u['mailboxes'] ?? []), 'is_string'))),
            'signatures' => $sigs,
            'created' => (int) ($u['created'] ?? 0),
        ];
    }
}
