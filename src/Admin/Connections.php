<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Users;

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
                    $this->updateTokens(function (array &$t) use ($id, $scope): void {
                        if (isset($t[$id]) && ($scope === null || ($t[$id]['user'] ?? Users::LEGACY_ADMIN) === $scope)) {
                            unset($t[$id]);
                        }
                    });
                    $ui->session->flash('ok', 'Token deleted.');
                    break;
                case 'create_token':
                    $newToken = 'amm_' . bin2hex(random_bytes(24));
                    $name = mb_substr(trim($ui->post('name')), 0, 60) ?: 'token';
                    $days = (int) $ui->post('days');
                    $expires = in_array($days, [30, 90, 365], true) ? time() + $days * 86400 : 0;
                    $this->updateTokens(function (array &$t) use ($newToken, $name, $me, $expires): void {
                        $t[hash('sha256', $newToken)] = ['name' => $name, 'created' => time(), 'user' => $me, 'expires' => $expires];
                    });
                    break;
            }
            if ($newToken === null) {
                $ui->redirect('/admin/connections');
            }
        }
        $tokens = array_filter((array) $ui->cfg->get('api_tokens', []),
            fn ($t) => $scope === null || ($t['user'] ?? Users::LEGACY_ADMIN) === $scope);
        $ui->page('Connections', 'connections', [
            'clients' => $ui->oauth->clients($scope),
            'tokens' => $tokens,
            'newToken' => $newToken,
            'names' => array_map(fn ($u) => $u['name'], $ui->users->all()),
            'showPerson' => $scope === null && count($ui->users->all()) > 1,
            'mcpUrl' => $ui->url('/mcp'),
        ]);
    }

    /** @param callable(array &$tokens): void $change */
    private function updateTokens(callable $change): void
    {
        $tokens = (array) $this->ui->cfg->get('api_tokens', []);
        $change($tokens);
        $this->ui->cfg->set('api_tokens', $tokens);
        $this->ui->cfg->save();
    }
}
