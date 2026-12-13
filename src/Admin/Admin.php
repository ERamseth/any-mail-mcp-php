<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Config;
use AnyMailMcp\Http;
use AnyMailMcp\OAuth;
use AnyMailMcp\Setup\ProviderHints;

/** Router for the setup wizard (/setup) and the admin area (/admin...). Plain HTML forms, no JavaScript. */
final class Admin
{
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
        if ($route === '/admin/login') {
            self::login($ui);
        }
        if (!$ui->session->valid()) {
            $ui->redirect('/admin/login');
        }
        if ($ui->isPost() && !$ui->session->checkCsrf()) {
            $ui->message('Session expired', 'The form was too old. Please go back and try again.', 400);
        }
        match ($route) {
            '/admin', '/admin/' => self::dashboard($ui),
            '/admin/account' => (new Accounts($ui))->handle(),
            '/admin/connections' => (new Connections($ui))->handle(),
            '/admin/password' => self::password($ui),
            '/admin/logout' => self::logout($ui),
            default => $ui->message('Not found', 'This page does not exist.', 404),
        };
    }

    private static function login(Ui $ui): never
    {
        if ($ui->session->valid()) {
            $ui->redirect('/admin');
        }
        $error = null;
        if ($ui->isPost()) {
            $r = $ui->oauth->checkPassword(Http::clientIp($ui->cfg), $ui->post('password'));
            if ($r === true) {
                $ui->session->start();
                $ui->redirect('/admin');
            }
            $error = $r;
        }
        $ui->page('Admin login', 'login', ['error' => $error], $error ? 403 : 200);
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
        $ui->page('Overview', 'dashboard', [
            'mcpUrl' => $ui->url('/mcp'),
            'accounts' => $ui->cfg->accounts(),
            'connected' => $ui->oauth->clients() !== [] || $ui->cfg->get('api_tokens', []) !== [],
        ]);
    }

    private static function password(Ui $ui): never
    {
        $error = null;
        if ($ui->isPost()) {
            $pw = $ui->post('password');
            $r = $ui->oauth->checkPassword(Http::clientIp($ui->cfg), $ui->post('current'));
            $error = $r !== true ? $r : Setup::passwordProblem($pw, $ui->post('password2'));
            if ($error === null) {
                $ui->cfg->set('admin_password_hash', password_hash($pw, PASSWORD_DEFAULT));
                $ui->cfg->save();
                $ui->session->endAll();
                $ui->session->start();
                $ui->session->flash('ok', 'Password changed. Connected apps stay connected; remove them under Connections if needed.');
                $ui->redirect('/admin');
            }
        }
        $ui->page('Change admin password', 'password', ['error' => $error]);
    }
}
