<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\OAuth;

/**
 * Connected apps (sign out) and static access tokens (create, delete).
 * Everyone manages their own; admins see and can end everyone's connections.
 */
final class Connections
{
    public function __construct(private readonly Ui $ui)
    {
    }

    public function handle(): never
    {
        $ui = $this->ui;
        $me = $ui->userId();
        $scope = $ui->isAdmin() ? null : $me;
        $newToken = null;
        $manual = null;
        $manualError = null;
        if ($ui->isPost()) {
            $id = $ui->post('id');
            $owner = $ui->post('user');
            switch ($ui->post('action')) {
                case 'revoke':
                    if ($scope === null || $owner === $me) {
                        $ui->oauth->revokeClient($id, $owner);
                        $ui->session->flash('ok', 'Signed out. That app has to sign in again.');
                    }
                    break;
                case 'delete_token':
                    $ui->oauth->deleteApiTokens([$id], $scope);
                    $ui->session->flash('ok', 'Token deleted.');
                    break;
                case 'create_token':
                    $days = (int) $ui->post('days');
                    $newToken = OAuth::createApiToken($ui->cfg, mb_substr(trim($ui->post('name')), 0, 60) ?: 'token', $me,
                        in_array($days, [30, 90, 365], true) ? time() + $days * 86400 : 0);
                    break;
                case 'manual_client':
                    [$manual, $manualError] = $this->manualClient(trim($ui->post('callback')));
                    break;
            }
            if ($newToken === null && $manual === null && $manualError === null) {
                $ui->redirect('/admin/connections');
            }
        }
        $names = $ui->userNames();
        $ui->page('Connections', 'connections', [
            'clients' => $ui->oauth->clients($scope),
            'tokens' => $ui->oauth->apiTokens($scope),
            'newToken' => $newToken,
            'names' => $names,
            'showPerson' => $scope === null && count($names) > 1,
            'mcpUrl' => $ui->url('/mcp'),
            'manual' => $manual,
            'manualError' => $manualError,
            'callback' => $ui->isPost() ? trim($ui->post('callback')) : '',
        ]);
    }

    /**
     * Registers an OAuth client for one callback URL and returns everything an app's manual OAuth form asks for.
     * Needed when a hoster's firewall blocks the app's automatic setup requests (ChatGPT: User-Agent "aiohttp").
     * @return array{0: ?array<string, string>, 1: ?string} [values, error]
     */
    private function manualClient(string $callback): array
    {
        $ui = $this->ui;
        if ($callback === '' || strlen($callback) > 500 || !$ui->oauth->redirectAllowed($callback)) {
            return [null, 'Paste the callback URL exactly as your app shows it (for ChatGPT it starts with https://chatgpt.com/). '
                . 'Allowed hosts: ' . implode(', ', $ui->cfg->redirectHosts()) . '. Out of the box only Claude may sign in; '
                . 'the Guide shows under "Connect" how an admin allows another app.'];
        }
        $host = (string) parse_url($callback, PHP_URL_HOST);
        $name = (str_contains($host, 'chatgpt') ? 'ChatGPT' : (str_contains($host, 'claude') ? 'Claude' : $host)) . ' (set up by hand)';
        $created = $ui->oauth->createClient($name, [$callback], 'none', \AnyMailMcp\Http::clientIp($ui->cfg));
        if ($created === null) {
            return [null, 'Too many apps were registered in the last hour. Please try again later.'];
        }
        return [[
            'OAuth client ID' => $created[0],
            'Token endpoint auth method' => 'none',
            'Scopes / base scopes' => OAuth::SCOPE,
            'Auth URL' => $ui->url('/oauth/authorize'),
            'Token URL' => $ui->url('/oauth/token'),
            'Registration URL' => $ui->url('/oauth/register'),
            'Authorization server base' => $ui->base,
            'Resource' => $ui->url('/mcp'),
        ], null];
    }
}
