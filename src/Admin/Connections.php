<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

/** Connected OAuth apps (remove) and static access tokens (create, delete). */
final class Connections
{
    public function __construct(private readonly Ui $ui)
    {
    }

    public function handle(): never
    {
        $ui = $this->ui;
        $newToken = null;
        if ($ui->isPost()) {
            $id = $ui->post('id');
            switch ($ui->post('action')) {
                case 'revoke':
                    $ui->oauth->revokeClient($id);
                    $ui->session->flash('ok', 'Connection removed. That app has to sign in again.');
                    break;
                case 'delete_token':
                    $this->updateTokens(function (array &$t) use ($id): void {
                        unset($t[$id]);
                    });
                    $ui->session->flash('ok', 'Token deleted.');
                    break;
                case 'create_token':
                    $newToken = 'amm_' . bin2hex(random_bytes(24));
                    $name = mb_substr(trim($ui->post('name')), 0, 60) ?: 'token';
                    $this->updateTokens(function (array &$t) use ($newToken, $name): void {
                        $t[hash('sha256', $newToken)] = ['name' => $name, 'created' => time()];
                    });
                    break;
            }
            if ($newToken === null) {
                $ui->redirect('/admin/connections');
            }
        }
        $ui->page('Connections', 'connections', [
            'clients' => $ui->oauth->clients(),
            'tokens' => (array) $ui->cfg->get('api_tokens', []),
            'newToken' => $newToken,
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
