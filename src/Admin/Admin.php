<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Account;
use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\Http;
use AnyMailMcp\I18n;
use AnyMailMcp\Mail\Imap;
use AnyMailMcp\Mail\Smtp;
use AnyMailMcp\OAuth;
use AnyMailMcp\Page;
use AnyMailMcp\Setup\Autodetect;
use AnyMailMcp\Setup\Requirements;
use Throwable;

/** Setup wizard (/setup) and admin area (/admin...). Plain HTML forms, no JavaScript. */
final class Admin
{
    /** Setup stays open this long after the first visit; afterwards data/admin.php must be deleted to reopen it. */
    public const SETUP_WINDOW = 3600;
    private const SETUP_COOKIE = 'amm_setup';

    private Session $session;

    public function __construct(private readonly Config $cfg, private readonly OAuth $oauth, private readonly string $base)
    {
        $this->session = Session::forConfig($cfg);
    }

    public function handle(string $route): never
    {
        if ($route === '/setup') {
            $this->setup();
        }
        if (!$this->cfg->isInstalled()) {
            Http::redirect($this->base . '/setup');
        }
        if ($route === '/admin/login') {
            $this->login();
        }
        if (!$this->session->valid()) {
            Http::redirect($this->base . '/admin/login');
        }
        if (Http::method() === 'POST' && !$this->session->checkCsrf()) {
            $this->page('Session expired', '<p>The form was too old. <a href="' . $this->url('/admin') . '">Back</a></p>', 400);
        }
        match ($route) {
            '/admin', '/admin/' => $this->dashboard(),
            '/admin/account' => $this->account(),
            '/admin/connections' => $this->connections(),
            '/admin/password' => $this->password(),
            '/admin/logout' => $this->logout(),
            default => $this->page('Not found', '<p>This page does not exist.</p>', 404),
        };
    }

    // ------------------------------------------------------------------ setup

    private function setup(): never
    {
        if ($this->cfg->isInstalled()) {
            Http::redirect($this->base . '/admin');
        }
        $checks = Requirements::check($this->cfg, $this->base);
        $ok = Requirements::passed($checks);
        $started = $ok ? $this->session->store()->transaction(function (array &$d): int {
            return $d['setup_started'] ??= time();
        }) : time();
        if (time() - $started > self::SETUP_WINDOW) {
            $this->page('Setup locked', '<p>Setup was opened more than an hour ago and was not finished, so it locked itself. '
                . 'This protects a freshly uploaded installation from strangers.</p><p>To reopen it for another hour, delete the file '
                . '<code>admin.php</code> in the data folder (<code>' . Http::e($this->cfg->dataDir) . '</code>) with your hosting file manager or FTP, then reload this page.</p>', 403);
        }

        $error = null;
        if (Http::method() === 'POST' && $ok) {
            $cookie = $_COOKIE[self::SETUP_COOKIE] ?? '';
            $pw = (string) ($_POST['password'] ?? '');
            if (!is_string($cookie) || $cookie === '' || !hash_equals($cookie, (string) ($_POST['csrf'] ?? ''))) {
                $error = 'The form expired. Please try again.';
            } elseif (mb_strlen($pw) < 12) {
                $error = 'The password needs at least 12 characters.';
            } elseif ($pw !== (string) ($_POST['password2'] ?? '')) {
                $error = 'The two passwords differ.';
            } else {
                $this->cfg->set('admin_password_hash', password_hash($pw, PASSWORD_DEFAULT));
                $this->cfg->save();
                $this->session->start();
                $this->session->flash('ok', 'Admin password saved. Now add your first mailbox.');
                Http::redirect($this->base . '/admin/account');
            }
        }

        $token = bin2hex(random_bytes(16));
        setcookie(self::SETUP_COOKIE, $token, ['path' => Http::basePath() . '/', 'secure' => Http::isHttps($this->cfg), 'httponly' => true, 'samesite' => 'Strict']);
        $rows = '';
        foreach ($checks as [$label, $status, $detail]) {
            $rows .= '<tr><td>' . ['ok' => '✅', 'warn' => '⚠️', 'fail' => '❌'][$status] . '</td><td>' . Http::e($label)
                . '</td><td class="muted">' . Http::e($detail) . '</td></tr>';
        }
        $body = '<p>Welcome! Setup takes two steps: choose an admin password, then add a mailbox.</p>'
            . '<h2>1. Server check</h2><table>' . $rows . '</table>';
        if (!$ok) {
            $body .= $this->alert('err', 'Please fix the items marked ❌ (ask your hosting provider if needed), then reload this page.');
        } else {
            $body .= '<h2>2. Admin password</h2><p class="muted">You will type it when you connect Claude or ChatGPT and when you open this admin area. '
                . 'Use a long, unique password (a password manager helps).</p>'
                . ($error ? $this->alert('err', $error) : '')
                . '<form method="post"><input type="hidden" name="csrf" value="' . $token . '">'
                . '<label for="pw">Admin password</label><input id="pw" type="password" name="password" minlength="12" autocomplete="new-password" required>'
                . '<label for="pw2">Repeat</label><input id="pw2" type="password" name="password2" minlength="12" autocomplete="new-password" required>'
                . '<div class="row"><button>Save and continue</button></div></form>'
                . '<p class="muted">For your safety this page locks itself ' . (int) ceil((self::SETUP_WINDOW - (time() - $started)) / 60) . ' minutes from now if setup is not finished.</p>';
        }
        $this->page('Set up any-mail-mcp', $body, 200, false);
    }

    // ------------------------------------------------------------------ login

    private function login(): never
    {
        if ($this->session->valid()) {
            Http::redirect($this->base . '/admin');
        }
        $error = null;
        if (Http::method() === 'POST') {
            $r = $this->oauth->checkPassword(Http::clientIp($this->cfg), (string) ($_POST['password'] ?? ''));
            if ($r === true) {
                $this->session->start();
                Http::redirect($this->base . '/admin');
            }
            $error = $r;
        }
        $this->page('Admin login', ($error ? $this->alert('err', $error) : '')
            . '<form method="post"><label for="pw">Admin password</label>'
            . '<input id="pw" type="password" name="password" autocomplete="current-password" autofocus required>'
            . '<div class="row"><button>Sign in</button></div></form>', $error ? 403 : 200, false);
    }

    private function logout(): never
    {
        if (Http::method() === 'POST') {
            $this->session->end();
        }
        Http::redirect($this->base . '/admin/login');
    }

    // ------------------------------------------------------------------ dashboard

    private function dashboard(): never
    {
        $mcp = $this->base . '/mcp';
        $accounts = $this->cfg->accounts();
        $rows = '';
        foreach ($accounts as $a) {
            $perm = implode(', ', array_keys(array_filter($a['permissions']))) ?: 'read + drafts only';
            $rows .= '<tr><td><a href="' . $this->url('/admin/account?email=' . rawurlencode($a['email'])) . '">' . Http::e($a['email']) . '</a>'
                . ($a['name'] !== '' ? '<div class="muted">' . Http::e($a['name']) . '</div>' : '') . '</td>'
                . '<td class="muted">' . Http::e($perm) . '</td></tr>';
        }
        $body = '<h2>Connect</h2><p>Connector URL:</p><p><code class="big">' . Http::e($mcp) . '</code></p>'
            . '<details><summary>How to connect</summary>'
            . '<p><b>claude.ai, Claude Desktop and mobile:</b> Settings → Connectors → Add custom connector → paste the URL → Add. '
            . 'Click Connect and sign in with the admin password. The connector then works in all your Claude apps.</p>'
            . '<p><b>Claude Code:</b> <code>claude mcp add --transport http any-mail ' . Http::e($mcp) . '</code>, then <code>/mcp</code> to sign in.</p>'
            . '<p><b>ChatGPT:</b> Settings → Apps &amp; Connectors → Advanced → enable developer mode, then Create → paste the URL, authentication OAuth.</p>'
            . '<p><b>Other clients without OAuth:</b> create an access token under <a href="' . $this->url('/admin/connections') . '">Connections</a>.</p>'
            . '</details>'
            . '<h2>Mailboxes</h2>'
            . ($rows !== '' ? '<table>' . $rows . '</table>' : '<p class="muted">No mailbox yet.</p>')
            . '<div class="row"><a class="button" href="' . $this->url('/admin/account') . '">Add mailbox</a></div>';
        $this->page('any-mail-mcp', $body);
    }

    // ------------------------------------------------------------------ accounts

    private function account(): never
    {
        $crypto = new Crypto($this->cfg->dataDir);
        $editing = isset($_GET['email']) ? ($this->cfg->accounts()[strtolower((string) $_GET['email'])] ?? null) : null;
        if (isset($_GET['email']) && $editing === null) {
            $this->page('Not found', '<p>Unknown mailbox.</p>', 404);
        }
        $action = Http::method() === 'POST' ? (string) ($_POST['action'] ?? '') : '';

        if ($editing === null && $action === '') {
            $this->accountStart();
        }
        if ($action === 'remove' && $editing !== null) {
            $all = $this->cfg->get('accounts', []);
            unset($all[$editing['email']]);
            $this->cfg->set('accounts', $all);
            $this->cfg->save();
            $this->session->flash('ok', 'Removed ' . $editing['email'] . '.');
            Http::redirect($this->base . '/admin');
        }
        if ($action === 'detect') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
                $this->accountStart('Please enter the e-mail address and its password.');
            }
            if (isset($this->cfg->accounts()[$email])) {
                $this->accountStart($email . ' is already set up.');
            }
            $det = new Autodetect();
            $found = $det->detect($email);
            $f = [
                'email' => $email, 'name' => trim((string) ($_POST['name'] ?? '')), 'language' => (string) ($_POST['language'] ?? 'en'),
                'imap' => ($found['imap'] ?? ['host' => '', 'port' => 993, 'encryption' => 'ssl', 'username' => $email]) + ['password' => $crypto->encrypt($password)],
                'smtp' => ($found['smtp'] ?? ['host' => '', 'port' => 465, 'encryption' => 'ssl', 'username' => $email]) + ['password' => ''],
                'permissions' => [],
            ];
            $note = $found !== null
                ? $this->alert('ok', 'Server settings found via ' . $found['source'] . '. Check them and click "Test and save".')
                : $this->alert('warn', 'No settings found automatically. Your mail provider\'s help pages list them ("IMAP" and "SMTP").');
            $this->accountForm($f, true, $note);
        }

        $f = $this->formAccount($editing, $crypto);
        if ($action === 'save') {
            $acc = Account::normalize($f);
            $errors = $this->validate($acc);
            $report = '';
            if ($errors === []) {
                [$okAll, $report] = $this->connectionTest(Account::withSecrets($acc, $crypto));
                if (!$okAll && empty($_POST['save_anyway'])) {
                    $errors[] = 'The connection test failed (details below). Fix the settings, or tick "Save anyway".';
                }
            }
            if ($errors === []) {
                $all = $this->cfg->get('accounts', []);
                $stored = $f;
                unset($stored['email']);
                $stored += array_intersect_key($all[$acc['email']] ?? [], ['signature' => 1, 'folders' => 1, 'save_sent' => 1]);
                $all[$acc['email']] = $stored;
                $this->cfg->set('accounts', $all);
                $this->cfg->save();
                $this->session->flash('ok', 'Saved ' . $acc['email'] . '.');
                Http::redirect($this->base . '/admin/account?email=' . rawurlencode($acc['email']));
            }
            $this->accountForm($f, $editing === null, $this->alert('err', implode(' ', $errors)) . $report);
        }
        if ($action === 'test' && $editing !== null) {
            [, $report] = $this->connectionTest(Account::withSecrets($editing, $crypto));
            $this->accountForm($f, false, $report);
        }
        $this->accountForm($f, false);
    }

    private function accountStart(?string $error = null): never
    {
        $langs = '';
        foreach (I18n::LANGUAGES as $l) {
            $langs .= '<option value="' . $l . '"' . (($_POST['language'] ?? 'en') === $l ? ' selected' : '') . '>' . ['en' => 'English', 'de' => 'Deutsch'][$l] . '</option>';
        }
        $this->page('Add mailbox', ($error ? $this->alert('err', $error) : '')
            . '<form method="post" action="' . $this->url('/admin/account') . '">' . $this->csrfField()
            . '<input type="hidden" name="action" value="detect">'
            . '<label for="email">E-mail address</label><input id="email" type="email" name="email" value="' . Http::e((string) ($_POST['email'] ?? '')) . '" autocomplete="off" required>'
            . '<label for="pw">Password of this mailbox</label><input id="pw" type="password" name="password" autocomplete="new-password" required>'
            . '<p class="muted">Gmail, iCloud, Yahoo and others need an <b>app password</b> here, not your normal password. Stored encrypted.</p>'
            . '<label for="name">Your name as shown to recipients</label><input id="name" name="name" value="' . Http::e((string) ($_POST['name'] ?? '')) . '">'
            . '<label for="lang">Language for texts the server writes (e.g. "Accepted:")</label><select id="lang" name="language">' . $langs . '</select>'
            . '<div class="row"><button>Find server settings</button><a class="button secondary" href="' . $this->url('/admin') . '">Cancel</a></div>'
            . '</form>', $error ? 400 : 200);
    }

    /** Account form state from POST (or the stored account when nothing was posted). */
    private function formAccount(?array $editing, Crypto $crypto): array
    {
        if (Http::method() !== 'POST' && $editing !== null) {
            return $editing;
        }
        $p = $_POST;
        $email = $editing['email'] ?? strtolower(trim((string) ($p['email'] ?? '')));
        $f = ['email' => $email, 'name' => trim((string) ($p['name'] ?? '')), 'language' => (string) ($p['language'] ?? 'en'), 'permissions' => []];
        foreach (['imap', 'smtp'] as $k) {
            $s = (array) ($p[$k] ?? []);
            $f[$k] = [
                'host' => trim((string) ($s['host'] ?? '')), 'port' => (int) ($s['port'] ?? 0),
                'encryption' => (string) ($s['encryption'] ?? 'ssl'), 'username' => trim((string) ($s['username'] ?? '')),
                'validate_cert' => empty($s['skip_cert']),
            ];
        }
        // Passwords: a typed one wins; otherwise the hidden encrypted value (new account) or the stored one.
        $imapPw = (string) ($p['imap']['password'] ?? '');
        $f['imap']['password'] = $imapPw !== '' ? $crypto->encrypt($imapPw)
            : (self::enc($p['imap']['password_enc'] ?? null) ?? ($editing['imap']['password'] ?? ''));
        if (!empty($p['smtp']['same_password'])) {
            $f['smtp']['password'] = $f['imap']['password'];
        } else {
            $smtpPw = (string) ($p['smtp']['password'] ?? '');
            $f['smtp']['password'] = $smtpPw !== '' ? $crypto->encrypt($smtpPw)
                : (self::enc($p['smtp']['password_enc'] ?? null) ?? ($editing['smtp']['password'] ?? ''));
        }
        foreach (Account::PERMISSIONS as $perm) {
            $f['permissions'][$perm] = !empty($p['permissions'][$perm]);
        }
        return $f;
    }

    private static function enc(mixed $v): ?string
    {
        return is_string($v) && str_starts_with($v, 'enc:') ? $v : null;
    }

    private function validate(array $a): array
    {
        $e = [];
        if (!filter_var($a['email'], FILTER_VALIDATE_EMAIL)) {
            $e[] = 'Invalid e-mail address.';
        }
        foreach (['imap' => 'IMAP', 'smtp' => 'SMTP'] as $k => $label) {
            if (!Autodetect::validHost($a[$k]['host']) && !filter_var($a[$k]['host'], FILTER_VALIDATE_IP)) {
                $e[] = $label . ' server name is missing or invalid.';
            }
            if ($a[$k]['port'] < 1 || $a[$k]['port'] > 65535) {
                $e[] = $label . ' port is invalid.';
            }
            if ($a[$k]['password'] === '') {
                $e[] = $label . ' password is missing.';
            }
        }
        return $e;
    }

    /** @return array{0: bool, 1: string} overall result and an HTML report */
    private function connectionTest(array $acc): array
    {
        $lines = [];
        $ok = true;
        try {
            $im = new Imap($acc);
            $n = count($im->folders());
            $sp = [];
            foreach (['sent' => 'Sent', 'drafts' => 'Drafts', 'trash' => 'Trash'] as $k => $label) {
                $sp[] = $label . ': ' . ($im->specialFolder($k) ?? 'not found');
            }
            $lines[] = ['ok', 'IMAP: signed in, ' . $n . ' folders. ' . implode(', ', $sp) . '.'];
        } catch (Throwable $e) {
            $ok = false;
            $lines[] = ['err', 'IMAP: ' . $e->getMessage()];
        } finally {
            unset($im);
        }
        $r = Smtp::test($acc['smtp'], $acc['email']);
        if ($r['ok']) {
            $lines[] = ['ok', 'SMTP: signed in, sending works.'];
        } else {
            $ok = false;
            $lines[] = ['err', 'SMTP: ' . $r['error']];
        }
        $html = '';
        foreach ($lines as [$kind, $msg]) {
            $html .= $this->alert($kind, $msg);
        }
        return [$ok, $html];
    }

    private function accountForm(array $f, bool $isNew, string $notice = ''): never
    {
        $f = Account::normalize($f) + ['_raw' => $f];
        $raw = $f['_raw'];
        $sel = fn (string $name, array $opts, string $cur) => '<select name="' . $name . '">' . implode('', array_map(
            fn ($v, $l) => '<option value="' . $v . '"' . ($v === $cur ? ' selected' : '') . '>' . $l . '</option>', array_keys($opts), $opts)) . '</select>';
        $server = function (string $k, string $label) use ($f, $raw, $sel, $isNew): string {
            $s = $f[$k];
            $h = '<fieldset><legend>' . $label . '</legend><div class="grid">'
                . '<div><label>Server</label><input name="' . $k . '[host]" value="' . Http::e($s['host']) . '" required></div>'
                . '<div><label>Port</label><input name="' . $k . '[port]" type="number" min="1" max="65535" value="' . $s['port'] . '" required></div>'
                . '<div><label>Encryption</label>' . $sel($k . '[encryption]', ['ssl' => 'SSL/TLS', 'starttls' => 'STARTTLS', 'none' => 'none (insecure)'], $s['encryption']) . '</div>'
                . '<div><label>Username</label><input name="' . $k . '[username]" value="' . Http::e($s['username']) . '"></div></div>';
            $enc = self::enc($raw[$k]['password'] ?? null);
            if ($k === 'smtp') {
                $same = $isNew ? ($raw['smtp']['password'] ?? '') === '' || $raw['smtp']['password'] === $raw['imap']['password']
                    : $s['password'] === $f['imap']['password'];
                $h .= '<label class="check"><input type="checkbox" name="smtp[same_password]" value="1"' . ($same ? ' checked' : '') . '> Same password as IMAP</label>';
            }
            if ($isNew && $enc !== null) {
                $h .= '<input type="hidden" name="' . $k . '[password_enc]" value="' . Http::e($enc) . '">';
            }
            $h .= '<label>' . ($isNew && $k === 'imap' ? 'Password (leave empty to keep the one you entered)' : 'New password (leave empty to keep)') . '</label>'
                . '<input type="password" name="' . $k . '[password]" autocomplete="new-password">'
                . '<label class="check"><input type="checkbox" name="' . $k . '[skip_cert]" value="1"' . ($s['validate_cert'] ? '' : ' checked') . '> Skip certificate check (only for servers with self-signed certificates)</label>';
            return $h . '</fieldset>';
        };
        $perms = ['send' => 'Send mail (otherwise only drafts that you send yourself)', 'move' => 'Move mail between folders',
            'delete' => 'Delete mail (to the trash; permanent delete only from the trash)', 'folders' => 'Create, rename and delete folders'];
        $permHtml = '<fieldset><legend>What the AI may do</legend><p class="muted">Reading, searching, flags and drafts are always allowed.</p>';
        foreach ($perms as $p => $label) {
            $permHtml .= '<label class="check"><input type="checkbox" name="permissions[' . $p . ']" value="1"' . ($f['permissions'][$p] ? ' checked' : '') . '> ' . Http::e($label) . '</label>';
        }
        $permHtml .= '</fieldset>';
        $langs = $sel('language', ['en' => 'English', 'de' => 'Deutsch'], $f['language']);
        $action = $this->url('/admin/account' . ($isNew ? '' : '?email=' . rawurlencode($f['email'])));
        $body = $notice
            . '<form method="post" action="' . Http::e($action) . '">' . $this->csrfField()
            . ($isNew ? '<input type="hidden" name="email" value="' . Http::e($f['email']) . '">' : '')
            . '<div class="grid"><div><label>Name shown to recipients</label><input name="name" value="' . Http::e($f['name']) . '"></div>'
            . '<div><label>Language</label>' . $langs . '</div></div>'
            . $server('imap', 'Incoming mail (IMAP)') . $server('smtp', 'Outgoing mail (SMTP)') . $permHtml
            . '<label class="check"><input type="checkbox" name="save_anyway" value="1"> Save anyway if the connection test fails</label>'
            . '<div class="row"><button name="action" value="save">Test and save</button>'
            . ($isNew ? '' : '<button class="secondary" name="action" value="test" formnovalidate>Test connection</button>')
            . '<a class="button secondary" href="' . $this->url('/admin') . '">Back</a></div></form>';
        if (!$isNew) {
            $body .= '<form method="post" action="' . Http::e($action) . '" class="danger">' . $this->csrfField()
                . '<button class="danger" name="action" value="remove">Remove this mailbox</button>'
                . '<span class="muted"> Only removes it from any-mail-mcp; no mail is deleted.</span></form>';
        }
        $this->page(($isNew ? 'Add ' : '') . $f['email'], $body);
    }

    // ------------------------------------------------------------------ connections and tokens

    private function connections(): never
    {
        $newToken = null;
        if (Http::method() === 'POST') {
            $do = (string) ($_POST['action'] ?? '');
            $id = (string) ($_POST['id'] ?? '');
            if ($do === 'revoke') {
                $this->oauth->revokeClient($id);
                $this->session->flash('ok', 'Connection removed. That app must sign in again.');
            } elseif ($do === 'revoke_token') {
                $tokens = $this->cfg->get('api_tokens', []);
                unset($tokens[$id]);
                $this->cfg->set('api_tokens', $tokens);
                $this->cfg->save();
                $this->session->flash('ok', 'Token deleted.');
            } elseif ($do === 'create_token') {
                $newToken = 'amm_' . bin2hex(random_bytes(24));
                $tokens = $this->cfg->get('api_tokens', []);
                $tokens[hash('sha256', $newToken)] = ['name' => mb_substr(trim((string) ($_POST['name'] ?? '')) ?: 'token', 0, 60), 'created' => time()];
                $this->cfg->set('api_tokens', $tokens);
                $this->cfg->save();
            }
            if ($newToken === null) {
                Http::redirect($this->base . '/admin/connections');
            }
        }
        $date = fn (?int $t) => $t ? date('Y-m-d H:i', $t) : '–';
        $rows = '';
        foreach ($this->oauth->clients() as $id => $c) {
            $rows .= '<tr><td>' . Http::e($c['name']) . '<div class="muted">' . Http::e((string) $c['redirect_host']) . '</div></td>'
                . '<td class="muted">added ' . $date($c['created']) . '<br>used ' . $date($c['last_used']) . '</td>'
                . '<td>' . $this->postButton('/admin/connections', ['action' => 'revoke', 'id' => $id], 'Remove', 'danger') . '</td></tr>';
        }
        $trows = '';
        foreach ((array) $this->cfg->get('api_tokens', []) as $hash => $t) {
            $trows .= '<tr><td>' . Http::e((string) ($t['name'] ?? 'token')) . '</td><td class="muted">created ' . $date((int) ($t['created'] ?? 0)) . '</td>'
                . '<td>' . $this->postButton('/admin/connections', ['action' => 'revoke_token', 'id' => (string) $hash], 'Delete', 'danger') . '</td></tr>';
        }
        $body = '<h2>Connected apps</h2><p class="muted">Apps that signed in with the admin password (OAuth).</p>'
            . ($rows !== '' ? '<table>' . $rows . '</table>' : '<p class="muted">None yet.</p>')
            . '<h2>Access tokens</h2><p class="muted">For clients without OAuth support. Send as header <code>Authorization: Bearer &lt;token&gt;</code>.</p>'
            . ($newToken ? $this->alert('ok', 'New token (copy it now, it is shown only once):') . '<p><code class="big">' . Http::e($newToken) . '</code></p>' : '')
            . ($trows !== '' ? '<table>' . $trows . '</table>' : '')
            . '<form method="post" class="inline">' . $this->csrfField() . '<input type="hidden" name="action" value="create_token">'
            . '<input name="name" placeholder="Name, e.g. n8n" maxlength="60"><button>Create token</button></form>';
        $this->page('Connections', $body);
    }

    private function password(): never
    {
        $error = null;
        if (Http::method() === 'POST') {
            $pw = (string) ($_POST['password'] ?? '');
            $r = $this->oauth->checkPassword(Http::clientIp($this->cfg), (string) ($_POST['current'] ?? ''));
            if ($r !== true) {
                $error = $r;
            } elseif (mb_strlen($pw) < 12) {
                $error = 'The new password needs at least 12 characters.';
            } elseif ($pw !== (string) ($_POST['password2'] ?? '')) {
                $error = 'The two passwords differ.';
            } else {
                $this->cfg->set('admin_password_hash', password_hash($pw, PASSWORD_DEFAULT));
                $this->cfg->save();
                $this->session->endAll();
                $this->session->start();
                $this->session->flash('ok', 'Password changed. Connected apps stay connected; remove them under Connections if needed.');
                Http::redirect($this->base . '/admin');
            }
        }
        $this->page('Change admin password', ($error ? $this->alert('err', $error) : '')
            . '<form method="post">' . $this->csrfField()
            . '<label>Current password</label><input type="password" name="current" autocomplete="current-password" required>'
            . '<label>New password (min. 12 characters)</label><input type="password" name="password" minlength="12" autocomplete="new-password" required>'
            . '<label>Repeat</label><input type="password" name="password2" minlength="12" autocomplete="new-password" required>'
            . '<div class="row"><button>Change password</button></div></form>');
    }

    // ------------------------------------------------------------------ helpers

    private function url(string $path): string
    {
        return $this->base . $path;
    }

    private function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="' . Http::e($this->session->csrf()) . '">';
    }

    private function postButton(string $path, array $fields, string $label, string $class = ''): string
    {
        $h = '<form method="post" action="' . Http::e($this->url($path)) . '" class="inline">' . $this->csrfField();
        foreach ($fields as $k => $v) {
            $h .= '<input type="hidden" name="' . Http::e($k) . '" value="' . Http::e($v) . '">';
        }
        return $h . '<button class="' . $class . '">' . Http::e($label) . '</button></form>';
    }

    private function alert(string $kind, string $msg): string
    {
        return '<div class="alert ' . $kind . '">' . Http::e($msg) . '</div>';
    }

    private function page(string $title, string $body, int $status = 200, ?bool $nav = null): never
    {
        $nav ??= $this->session->valid();
        $flash = '';
        if ($nav) {
            foreach ($this->session->takeFlash() as [$k, $m]) {
                $flash .= $this->alert($k, $m);
            }
            $flash = '<nav><a href="' . $this->url('/admin') . '">Overview</a><a href="' . $this->url('/admin/connections') . '">Connections</a>'
                . '<a href="' . $this->url('/admin/password') . '">Password</a>'
                . $this->postButton('/admin/logout', [], 'Sign out', 'link') . '</nav>' . $flash;
        }
        Http::html(Page::render($title, $flash . $body, true), $status);
    }
}
