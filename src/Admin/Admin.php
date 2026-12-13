<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\ActivityLog;
use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\Http;
use AnyMailMcp\MailboxStatus;
use AnyMailMcp\OAuth;
use AnyMailMcp\Setup\ProviderHints;
use AnyMailMcp\Users;

/**
 * Router for the setup wizard (/setup), invitations (/invite) and the signed-in area (/admin...).
 * Everyone signs in here; admins additionally manage mailboxes and people. Plain HTML forms, no JavaScript.
 */
final class Admin
{
    private const ADMIN_ONLY = ['/admin/account', '/admin/users'];

    public static function handle(Config $cfg, OAuth $oauth, string $base, string $route): never
    {
        $ui = new Ui($cfg, $oauth, Session::forConfig($cfg), $base);
        if ($route === '/setup') {
            (new Setup($ui))->handle();
        }
        if ($route === '/help') {
            $ui->page('Guide', 'help', ['base' => $base, 'hints' => ProviderHints::all()]);
        }
        if (!$cfg->isInstalled()) {
            $ui->redirect('/setup');
        }
        if ($route === '/invite') {
            self::invite($ui);
        }
        if ($route === '/admin/login') {
            self::login($ui);
        }
        if ($ui->user() === null) {
            $ui->redirect('/admin/login');
        }
        if ($ui->isPost() && !$ui->session->checkCsrf()) {
            $ui->message('Session expired', 'The form was too old. Please go back and try again.', 400);
        }
        if (in_array($route, self::ADMIN_ONLY, true)) {
            $ui->requireAdmin();
        }
        match ($route) {
            '/admin', '/admin/' => self::dashboard($ui),
            '/admin/account' => (new Accounts($ui))->handle(),
            '/admin/users' => (new People($ui))->handle(),
            '/admin/signature' => (new Signatures($ui))->handle(),
            '/admin/activity' => self::activity($ui),
            '/admin/stats' => self::stats($ui),
            '/admin/approvals' => (new ApprovalsPage($ui))->handle(),
            '/admin/connections' => (new Connections($ui))->handle(),
            '/admin/profile', '/admin/password' => self::profile($ui),
            '/admin/logout' => self::logout($ui),
            '/admin/updates' => self::updates($ui),
            default => $ui->message('Not found', 'This page does not exist.', 404),
        };
    }

    private static function login(Ui $ui): never
    {
        if ($ui->user() !== null) {
            $ui->redirect('/admin');
        }
        $error = null;
        if ($ui->isPost()) {
            [$id, $error] = $ui->oauth->checkLogin(Http::clientIp($ui->cfg), $ui->post('login'), $ui->post('password'));
            if ($id !== null) {
                $ui->session->start($id);
                $ui->pinPublicUrl();
                $ui->redirect('/admin');
            }
        }
        $ui->page('Sign in', 'login', ['error' => $error, 'login' => $ui->post('login')], $error ? 403 : 200);
    }

    /** One-time link from an admin: the person chooses their password and is signed in. */
    private static function invite(Ui $ui): never
    {
        $token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
        $id = $ui->users->idByInvite($token);
        if ($id === null) {
            $ui->message('Link expired', 'This invitation link is invalid or expired (links work for 7 days and only once). Ask your administrator for a new one.', 410);
        }
        $user = $ui->users->get($id);
        $error = null;
        if ($ui->isPost()) {
            $error = Users::passwordProblem($ui->post('password'), $ui->post('password2'));
            if ($error === null) {
                $ui->users->setPassword($id, $ui->post('password'));
                $ui->session->endAll($id);
                $ui->oauth->revokeUser($id); // a reset link also signs out apps connected with the old password
                $ui->session->start($id);
                $ui->session->flash('ok', 'Welcome, ' . $user['name'] . '! Your password is set. Now connect Claude or ChatGPT.');
                $ui->redirect('/admin');
            }
        }
        $ui->page('Welcome to any-mail-mcp', 'invite', ['user' => $user, 'error' => $error,
            'mailboxes' => $ui->users->mailboxesOf($user)], $error ? 400 : 200);
    }

    private static function updates(Ui $ui): never
    {
        $ui->requireAdmin();
        if ($ui->isPost()) {
            $check = new \AnyMailMcp\UpdateCheck($ui->cfg);
            match ($ui->post('action')) {
                'off' => $ui->cfg->set('update_check', false),
                'on' => $ui->cfg->set('update_check', true),
                default => null,
            };
            $ui->cfg->save();
            if ($ui->post('action') !== 'off') {
                $st = $check->checkNow();
                $new = $check->available(false);
                $ui->session->flash($st['error'] !== null ? 'warn' : 'ok', $st['error'] !== null ? 'Could not reach GitHub: ' . $st['error']
                    : ($new !== null ? 'Version ' . $new['version'] . ' is available.' : 'You have the latest version.'));
            } else {
                $ui->session->flash('ok', 'This installation no longer checks for new versions.');
            }
        }
        $ui->redirect('/help#updates');
    }

    private static function logout(Ui $ui): never
    {
        if ($ui->isPost()) {
            $ui->session->end();
        }
        $ui->redirect('/admin/login');
    }

    private static function dashboard(Ui $ui): never
    {
        $status = new MailboxStatus($ui->cfg, new Crypto($ui->cfg->dataDir));
        $accounts = $ui->visibleAccounts();
        if ($ui->isPost() && $ui->post('action') === 'use_address' && $ui->isAdmin() && ($other = $ui->otherAddress()) !== null) {
            $ui->cfg->set('public_url', $other);
            $ui->cfg->save();
            $ui->session->flash('ok', 'This site now uses ' . $other . '. Reconnect your apps with the new connector URL.');
            Http::redirect($other . '/admin');
        }
        if ($ui->isPost() && $ui->post('action') === 'check') {
            foreach ($accounts as $acc) {
                $status->check($acc);
            }
            $ui->session->flash('ok', 'All mailboxes checked.');
            $ui->redirect('/admin');
        }
        foreach (array_diff_key($accounts, $status->all()) as $acc) {
            $status->check($acc); // first visit after adding a mailbox
        }
        $user = $ui->user();
        $users = $ui->users->all();
        $usedBy = [];
        foreach ($users as $u) {
            foreach ($u['mailboxes'] as $mb) {
                $usedBy[$mb][] = $u['name'];
            }
        }
        $mine = $ui->userId();
        $ui->page('Overview', 'dashboard', [
            'mcpUrl' => $ui->url('/mcp'),
            'accounts' => $accounts,
            'mine' => $user['mailboxes'],
            'personal' => $user['signatures'],
            'usedBy' => $usedBy,
            'people' => count($users),
            'status' => $status->all(),
            'otherAddress' => $ui->isAdmin() ? $ui->otherAddress() : null,
            'dataInWebRoot' => $ui->isAdmin() && $ui->cfg->dataInWebRoot(),
            'lastUse' => (new ActivityLog($ui->cfg->dataDir))->lastUse(),
            'connected' => $ui->oauth->clients($mine) !== []
                || array_filter((array) $ui->cfg->get('api_tokens', []), fn ($t) => ($t['user'] ?? Users::LEGACY_ADMIN) === $mine) !== [],
        ]);
    }

    private static function activity(Ui $ui): never
    {
        $accounts = $ui->visibleAccounts();
        $account = isset($_GET['account']) && isset($accounts[(string) $_GET['account']]) ? (string) $_GET['account'] : null;
        $all = $ui->users->all();
        // People see their own activity; admins everyone's, optionally filtered by person.
        $person = $ui->isAdmin()
            ? (isset($_GET['person']) && isset($all[(string) $_GET['person']]) ? (string) $_GET['person'] : null)
            : $ui->userId();
        $changes = ($_GET['changes'] ?? '') === '1';
        $names = array_map(fn ($u) => $u['name'], $all);
        $entries = (new ActivityLog($ui->cfg->dataDir))->recent($account, $changes, 300, $person);
        $others = array_filter($entries, fn ($x) => ($x['user'] ?? null) !== null && $x['user'] !== $ui->userId()) !== [];
        $ui->page('Activity', 'activity', [
            'entries' => $entries, 'showNames' => $ui->isAdmin() && (count($all) > 1 || $others),
            'accounts' => array_keys($accounts), 'account' => $account, 'changes' => $changes,
            'people' => $ui->isAdmin() && count($all) > 1 ? $names : [], 'person' => $person, 'names' => $names,
        ]);
    }

    private static function stats(Ui $ui): never
    {
        $days = in_array((int) ($_GET['days'] ?? 30), [7, 30, 90, 365], true) ? (int) ($_GET['days'] ?? 30) : 30;
        $all = $ui->users->all();
        $person = $ui->isAdmin()
            ? (isset($_GET['person']) && isset($all[(string) $_GET['person']]) ? (string) $_GET['person'] : null)
            : $ui->userId();
        $s = (new \AnyMailMcp\Stats($ui->cfg->dataDir))->summary($days, $person);
        $ui->page('Statistics', 'stats', [
            's' => $s, 'days' => $days, 'person' => $person,
            'names' => array_map(fn ($u) => $u['name'], $all) + $s['names'],
            'people' => $ui->isAdmin() && count($all) > 1 ? array_map(fn ($u) => $u['name'], $all) : [],
            'peopleTotal' => count($all), 'mailboxesTotal' => count($ui->visibleAccounts()),
        ]);
    }

    private static function profile(Ui $ui): never
    {
        $user = $ui->user();
        $error = null;
        if ($ui->isPost() && $ui->post('action') === 'name') {
            $name = trim($ui->post('name'));
            $login = strtolower(trim($ui->post('login')));
            $error = $name === '' ? 'Please enter your name.' : Users::loginProblem($login);
            if ($error === null && $login !== $user['login']) {
                // A new login is a new way in: confirm it with the current password.
                [$ok, $problem] = $ui->oauth->checkLogin(Http::clientIp($ui->cfg), $user['login'], $ui->post('current'));
                $error = $ok === null ? ($ui->post('current') === '' ? 'Enter your current password to change your login.' : $problem) : null;
            }
            if ($error === null) {
                try {
                    $ui->users->update($ui->userId(), ['name' => mb_substr($name, 0, 80), 'login' => $login]);
                    $ui->session->flash('ok', $login !== $user['login'] ? 'Saved. You sign in with ' . $login . ' from now on.' : 'Saved.');
                    $ui->redirect('/admin/profile');
                } catch (\AnyMailMcp\UserError $x) {
                    $error = $x->getMessage();
                }
            }
        }
        if ($ui->isPost() && $ui->post('action') === 'password') {
            [$ok, $error] = $ui->oauth->checkLogin(Http::clientIp($ui->cfg), $user['login'], $ui->post('current'));
            $error ??= Users::passwordProblem($ui->post('password'), $ui->post('password2'));
            if ($ok !== null && $error === null) {
                $ui->users->setPassword($ui->userId(), $ui->post('password'));
                $ui->session->endAll($ui->userId());
                $ui->oauth->revokeUser($ui->userId()); // apps connected with the old password must sign in again
                $ui->session->start($ui->userId());
                $ui->session->flash('ok', 'Password changed. For safety, all your apps were signed out – reconnect Claude or ChatGPT with the new password.');
                $ui->redirect('/admin/profile');
            }
        }
        $ui->page('Your profile', 'profile', ['user' => $user, 'error' => $error,
            'mailboxes' => $ui->users->mailboxesOf($user)], $error ? 400 : 200);
    }
}
