<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Account;
use AnyMailMcp\Config;
use AnyMailMcp\ActivityLog;
use AnyMailMcp\MailboxStatus;
use AnyMailMcp\Crypto;
use AnyMailMcp\I18n;
use AnyMailMcp\Mail\Imap;
use AnyMailMcp\Mail\Instructions;
use AnyMailMcp\Mail\SenderCheck;
use AnyMailMcp\Mail\Smtp;
use AnyMailMcp\Setup\Autodetect;
use AnyMailMcp\Setup\ProviderHints;
use AnyMailMcp\Users;
use Throwable;

/**
 * Add, edit, test and remove mailboxes.
 *
 * Adding is two steps: address + password → autodetected settings to review → "Test and save".
 * The form in progress (with the password, encrypted) is kept in the admin session, never in
 * hidden form fields, so passwords are typed once and never sent back to the browser.
 */
final class Accounts
{
    private const DRAFT = 'account_draft';

    private readonly Crypto $crypto;
    /** The instruction channel fields as typed in the last fromPost(), for Instructions::settingsProblems(). */
    private array $typedAgent = ['address' => '', 'instructors' => [], 'copies' => []];
    private string $typedPhrase = '';

    public function __construct(private readonly Ui $ui)
    {
        $this->crypto = new Crypto($ui->cfg->dataDir);
    }

    public function handle(): never
    {
        $action = $this->ui->isPost() ? $this->ui->post('action') : '';
        if (!isset($_GET['email'])) {
            match ($action) {
                'detect' => $this->detect(),
                'save' => $this->save(null),
                default => $this->start(),
            };
        }
        $email = strtolower((string) $_GET['email']);
        $stored = $this->ui->cfg->accounts()[$email] ?? null;
        if ($stored === null) {
            $this->ui->message('Not found', 'Unknown mailbox.', 404);
        }
        match ($action) {
            'save' => $this->save($stored),
            'test' => $this->test($stored),
            'find_server' => $this->findServer($stored),
            'remove' => $this->remove($email),
            default => $this->edit($stored),
        };
    }

    // ------------------------------------------------------------------ steps

    private function start(?string $error = null): never
    {
        $this->ui->session->set(self::DRAFT, null);
        $this->ui->page('Add mailbox', 'account-start', [
            'error' => $error, 'email' => $this->ui->post('email'), 'name' => $this->ui->post('name'),
            'language' => $this->ui->post('language') ?: 'en', 'languages' => I18n::LANGUAGES,
            'first' => $this->ui->cfg->accounts() === [], 'hints' => ProviderHints::all(),
        ], $error ? 400 : 200);
    }

    private function detect(): never
    {
        $email = strtolower(trim($this->ui->post('email')));
        $password = $this->ui->post('password');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $this->start('Please enter the e-mail address and its password.');
        }
        if (isset($this->ui->cfg->accounts()[$email])) {
            $this->start($email . ' is already set up.');
        }
        $found = (new Autodetect())->detect($email);
        $secret = $this->crypto->encrypt($password);
        $acc = Account::normalize([
            'email' => $email, 'name' => trim($this->ui->post('name')), 'language' => $this->ui->post('language'),
            'imap' => ($found['imap'] ?? ['host' => '', 'port' => 993, 'encryption' => 'ssl']) + ['password' => $secret],
            'smtp' => ($found['smtp'] ?? ['host' => '', 'port' => 465, 'encryption' => 'ssl']) + ['password' => $secret],
        ]);
        $this->ui->session->set(self::DRAFT, $acc);
        $notice = $found !== null
            ? [['ok', 'Server settings found via ' . $found['source'] . '. Check them and click "Test and save".']]
            : [['warn', 'No settings found automatically. Your mail provider\'s help pages list them (look for "IMAP" and "SMTP").']];
        $this->showForm($acc, true, $notice, ProviderHints::for($email, $acc['imap']['host'], $acc['smtp']['host']));
    }

    private function edit(array $stored): never
    {
        $this->ui->session->set(self::DRAFT, null);
        $this->showForm($stored, false);
    }

    /** @param array|null $stored the saved account, or null while adding a new one */
    private function save(?array $stored): never
    {
        $base = $this->draftFor($stored);
        if ($base === null) {
            $this->start('The form expired. Please start again.');
        }
        $acc = $this->fromPost($base);
        $this->refuseIfAddedMeanwhile($stored, $acc['email']);
        $notice = array_map(fn ($m) => ['err', $m], array_merge($this->validate($acc), Instructions::settingsProblems($acc, $this->typedAgent, $this->typedPhrase)));
        if ($notice === []) {
            [$ok, $notice, $inbox, $imapError] = $this->connectionTest($acc);
            if (!$ok && $this->ui->post('save_anyway') === '') {
                array_unshift($notice, ['err', 'The connection test failed. Fix the settings, or tick "Save anyway".']);
            } else {
                $this->refuseIfAddedMeanwhile($stored, $acc['email']); // the test can take a while
                $this->persist($acc);
                $this->ui->users->setMailboxUsers($acc['email'], $this->postedAccess());
                (new MailboxStatus($this->ui->cfg, $this->crypto))->record($acc['email'], $inbox, $imapError);
                $this->ui->session->set(self::DRAFT, null);
                $this->ui->session->flash('ok', 'Saved ' . $acc['email'] . '.');
                $this->ui->redirect('/admin/account?email=' . rawurlencode($acc['email']));
            }
        }
        // Keep what was typed (incl. a new password) for the next attempt.
        $this->ui->session->set(self::DRAFT, $acc);
        $this->showForm($acc, $stored === null, $notice, ProviderHints::for($acc['email'], $acc['imap']['host'], $acc['smtp']['host']));
    }

    /** Adding must never overwrite a mailbox someone else added since this form was opened. */
    private function refuseIfAddedMeanwhile(?array $stored, string $email): void
    {
        if ($stored === null && isset(Config::load($this->ui->cfg->appDir)->accounts()[$email])) {
            $this->ui->session->set(self::DRAFT, null);
            $this->ui->session->flash('warn', $email . ' was added in the meantime, so your form was not saved. Here are its settings.');
            $this->ui->redirect('/admin/account?email=' . rawurlencode($email));
        }
    }

    private function test(array $stored): never
    {
        [, $notice, $inbox, $imapError] = $this->connectionTest($stored);
        (new MailboxStatus($this->ui->cfg, $this->crypto))->record($stored['email'], $inbox, $imapError);
        $this->showForm($stored, false, $notice);
    }

    /** Suggests the mail server's name for the sender check (see SenderCheck) from the newest e-mails; a person confirms it by saving. */
    private function findServer(array $stored): never
    {
        $acc = $this->fromPost($this->draftFor($stored) ?? $stored);
        try {
            $found = SenderCheck::detect(new Imap(Account::withSecrets($stored, $this->crypto)));
            if ($found !== null) {
                $acc['safety']['auth_server'] = $found['server'];
                $notice = ['ok', '"' . $found['server'] . '" stands in the sender check of ' . $found['count'] . ' of the newest ' . $found['of']
                    . ' e-mails. If that is your mail provider, click "Test and save" to use it.'];
            } else {
                $notice = ['warn', 'The newest e-mails carry no sender check from a mail server. Without one, attachments stay closed for everyone.'];
            }
        } catch (Throwable $e) {
            $notice = ['err', 'Could not read the inbox: ' . $e->getMessage()];
        }
        $this->ui->session->set(self::DRAFT, $acc);
        $this->showForm($acc, false, [$notice]);
    }

    private function remove(string $email): never
    {
        $this->ui->users->removeMailbox($email);
        $this->ui->session->flash('ok', 'Removed ' . $email . '. No mail was deleted.');
        $this->ui->redirect('/admin');
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<string> ids of the people ticked under "Who can use this mailbox" */
    private function postedAccess(): array
    {
        $posted = is_array($_POST['access'] ?? null) ? array_map('strval', array_keys($_POST['access'])) : [];
        return array_values(array_intersect($posted, array_keys($this->ui->users->all())));
    }

    /** The account the posted form edits: the session draft (same address) or the stored account. */
    private function draftFor(?array $stored): ?array
    {
        $draft = $this->ui->session->get(self::DRAFT);
        if (is_array($draft) && ($stored === null || $draft['email'] === $stored['email'])) {
            return $draft;
        }
        return $stored;
    }

    /** Applies the posted fields to $base; empty password fields keep the existing password. */
    private function fromPost(array $base): array
    {
        $acc = $base;
        $acc['name'] = trim($this->ui->post('name'));
        $acc['language'] = $this->ui->post('language');
        foreach (['imap', 'smtp'] as $k) {
            $p = is_array($_POST[$k] ?? null) ? $_POST[$k] : [];
            $str = fn (string $f) => is_string($p[$f] ?? null) ? trim($p[$f]) : '';
            $acc[$k] = [
                'host' => $str('host'), 'port' => (int) $str('port'), 'encryption' => $str('encryption'),
                'username' => $str('username'), 'validate_cert' => $str('skip_cert') === '',
                'password' => $str('password') !== '' ? $this->crypto->encrypt((string) $p['password']) : $base[$k]['password'],
            ];
        }
        if (is_string($_POST['smtp']['same_password'] ?? null)) {
            $acc['smtp']['password'] = $acc['imap']['password'];
        }
        $perm = is_array($_POST['permissions'] ?? null) ? $_POST['permissions'] : [];
        $acc['permissions'] = array_combine(Account::PERMISSIONS, array_map(fn ($x) => isset($perm[$x]), Account::PERMISSIONS));
        $acc['plain_text'] = $this->ui->post('plain_text') !== '';
        $safety = is_array($_POST['safety'] ?? null) ? $_POST['safety'] : [];
        $acc['safety'] = [
            'approval' => is_string($safety['approval'] ?? null) ? $safety['approval'] : 'new',
            'trusted' => preg_split('/[\s,;]+/', is_string($safety['trusted'] ?? null) ? $safety['trusted'] : '', -1, PREG_SPLIT_NO_EMPTY) ?: [],
            'max_per_hour' => (int) ($safety['max_per_hour'] ?? 10),
            'max_bulk' => (int) ($safety['max_bulk'] ?? 50),
            'auth_server' => is_string($safety['auth_server'] ?? null) ? $safety['auth_server'] : '',
        ];
        $agent = is_array($_POST['agent'] ?? null) ? $_POST['agent'] : [];
        $text = fn (string $f) => is_string($agent[$f] ?? null) ? trim($agent[$f]) : '';
        $list = fn (string $f) => preg_split('/[\s,;]+/', $text($f), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $this->typedAgent = ['address' => $text('address'), 'instructors' => $list('instructors'), 'copies' => $list('copies')];
        $this->typedPhrase = $text('phrase');
        $acc['agent'] = $this->typedAgent + [
            // Like passwords: never shown again, an empty field keeps it.
            'phrase' => $this->typedPhrase !== '' ? $this->crypto->encrypt($this->typedPhrase) : $base['agent']['phrase'],
            'smtp_username' => $text('smtp_username'),
            'smtp_password' => $text('smtp_username') === '' ? ''
                : ($text('smtp_password') !== '' ? $this->crypto->encrypt((string) $agent['smtp_password']) : $base['agent']['smtp_password']),
        ];
        return Account::normalize($acc);
    }

    /** @return list<string> */
    private function validate(array $a): array
    {
        $e = [];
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

    /** @return array{0: bool, 1: list<array{0: string, 1: string}>, 2: ?array, 3: ?string} overall result, messages, INBOX counters, IMAP error */
    private function connectionTest(array $acc): array
    {
        $acc = Account::withSecrets($acc, $this->crypto);
        $lines = [];
        $inbox = $imapError = null;
        try {
            $im = new Imap($acc);
            $count = count($im->folders());
            $special = [];
            foreach (['sent' => 'Sent', 'drafts' => 'Drafts', 'trash' => 'Trash'] as $k => $label) {
                $special[] = $label . ': ' . ($im->specialFolder($k) ?? 'not found');
            }
            $lines[] = ['ok', 'IMAP: signed in, ' . $count . ' folders. ' . implode(', ', $special) . '.'];
            $inbox = $im->status('INBOX');
        } catch (Throwable $e) {
            $imapError = $e->getMessage();
            $lines[] = ['err', 'IMAP: ' . $imapError];
        }
        unset($im);
        $smtp = Smtp::test($acc['smtp'], $acc['email']);
        $lines[] = $smtp['ok'] ? ['ok', 'SMTP: signed in, sending works.'] : ['err', 'SMTP: ' . $smtp['error']];
        $address = $acc['agent']['address'];
        if (Instructions::active($acc) && $acc['agent']['smtp_password'] !== '') {
            $smtp = Smtp::test(Instructions::smtp($acc, $address), $address);
            $lines[] = $smtp['ok'] ? ['ok', 'SMTP for ' . $address . ': signed in.'] : ['err', 'SMTP for ' . $address . ': ' . $smtp['error']];
        }
        return [!in_array('err', array_column($lines, 0), true), $lines, $inbox, $imapError];
    }

    /** Writes the form fields into the stored account, keeping settings the form does not show (signature, folders ...). */
    private function persist(array $acc): void
    {
        $this->ui->cfg->updateAccount($acc['email'], function (array $raw) use ($acc): array {
            foreach (['name', 'language', 'imap', 'smtp', 'permissions', 'plain_text', 'safety', 'agent'] as $k) {
                $raw[$k] = $acc[$k];
            }
            return $raw;
        });
    }

    /**
     * @param list<array{0: string, 1: string}> $notice
     * @param list<array> $hints provider-specific advice (app passwords etc.)
     */
    private function showForm(array $acc, bool $isNew, array $notice = [], array $hints = []): never
    {
        $failed = in_array('err', array_column($notice, 0), true);
        $this->ui->page(($isNew ? 'Add ' : '') . $acc['email'], 'account-form', [
            'acc' => $acc, 'isNew' => $isNew, 'notice' => $notice, 'languages' => I18n::LANGUAGES,
            'hints' => $hints, 'failed' => $failed,
            'people' => array_map(fn ($u) => $u['name'] . ' (' . $u['login'] . ')', $this->ui->users->all()),
            // With every box unticked nothing is posted: the form was still sent, by one of the buttons that keep what was entered.
            'access' => isset($_POST['access']) || ($this->ui->isPost() && in_array($this->ui->post('action'), ['save', 'find_server'], true)) ? $this->postedAccess()
                : ($isNew ? [$this->ui->userId()] : $this->ui->users->usersOf($acc['email'])),
            'activity' => $isNew ? [] : (new ActivityLog($this->ui->cfg->dataDir))->recent($acc['email'], false, 8),
            'action' => $this->ui->url('/admin/account' . ($isNew ? '' : '?email=' . rawurlencode($acc['email']))),
            'sameSmtpPassword' => $acc['smtp']['password'] === $acc['imap']['password'],
        ], $failed && $this->ui->post('action') === 'save' ? 400 : 200);
    }
}
