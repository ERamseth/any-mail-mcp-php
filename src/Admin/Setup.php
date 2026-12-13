<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Http;
use AnyMailMcp\Setup\Requirements;
use AnyMailMcp\Users;

/**
 * First-run wizard: server check, then the first admin account (name, e-mail, password). Afterwards it hands over to the admin
 * area to add the first mailbox. An unfinished setup locks itself after WINDOW seconds so a
 * freshly uploaded installation cannot be claimed by a stranger later on.
 */
final class Setup
{
    public const WINDOW = 3600;
    private const COOKIE = 'amm_setup';

    public function __construct(private readonly Ui $ui)
    {
    }

    public function handle(): never
    {
        $ui = $this->ui;
        if ($ui->cfg->isInstalled()) {
            $ui->redirect('/admin');
        }
        $checks = Requirements::check($ui->cfg, $ui->base);
        $ready = Requirements::passed($checks);
        $started = $ready ? $ui->session->store()->transaction(fn (array &$d): int => $d['setup_started'] ??= time()) : time();
        $left = self::WINDOW - (time() - $started);
        if ($left < 0) {
            $ui->page('Setup locked', 'setup-locked', ['dataDir' => $ui->cfg->dataDir], 403);
        }

        $error = null;
        if ($ui->isPost() && $ready) {
            $cookie = $_COOKIE[self::COOKIE] ?? '';
            $login = strtolower(trim($ui->post('login')));
            $error = is_string($cookie) && $cookie !== '' && hash_equals($cookie, $ui->post('csrf'))
                ? (Users::loginProblem($login) ?? Users::passwordProblem($ui->post('password'), $ui->post('password2')))
                : 'The form expired. Please try again.';
            if ($error === null) {
                [$id] = $ui->users->create($ui->post('name'), $login, 'admin', [], $ui->post('password'));
                $ui->session->start($id);
                $ui->pinPublicUrl();
                $ui->session->flash('ok', 'Your admin account is ready. Now add your first mailbox.');
                $ui->redirect('/admin/account');
            }
        }

        // Double-submit token: the setup form has no session yet.
        $token = bin2hex(random_bytes(16));
        setcookie(self::COOKIE, $token, ['path' => Http::basePath() . '/', 'secure' => Http::isHttps($ui->cfg), 'httponly' => true, 'samesite' => 'Strict']);
        $ui->page('Set up any-mail-mcp', 'setup', [
            'checks' => $checks, 'ready' => $ready, 'error' => $error, 'token' => $token, 'minutesLeft' => (int) ceil($left / 60),
            'name' => $ui->post('name'), 'login' => $ui->post('login'),
        ], $error ? 400 : 200);
    }
}
