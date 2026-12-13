<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\UserError;
use AnyMailMcp\Users;

/** Admins add people, choose their mailboxes and role, create invitation links and remove people. */
final class People
{
    public function __construct(private readonly Ui $ui)
    {
    }

    public function handle(): never
    {
        $ui = $this->ui;
        $invite = null;
        $error = null;
        if ($ui->isPost()) {
            try {
                $invite = match ($ui->post('action')) {
                    'create' => $this->create(),
                    'update' => $this->update(),
                    'invite' => $this->link($ui->post('id'), $ui->users->newInvite($ui->post('id'))),
                    'remove' => $this->remove(),
                    default => null,
                };
            } catch (UserError $e) {
                $error = $e->getMessage();
            }
            if ($invite === null && $error === null) {
                $ui->redirect('/admin/users');
            }
        }
        $ui->page('People', 'people', [
            'users' => $ui->users->all(), 'me' => $ui->userId(), 'mailboxes' => array_keys($ui->cfg->accounts()),
            'invite' => $invite, 'error' => $error,
        ], $error ? 400 : 200);
    }

    /** @return array{name: string, url: string} */
    private function create(): array
    {
        $login = strtolower(trim($this->ui->post('login')));
        if ($problem = Users::loginProblem($login)) {
            throw new UserError($problem);
        }
        [$id, $token] = $this->ui->users->create($this->ui->post('name'), $login, $this->ui->post('role'), $this->mailboxes());
        return $this->link($id, (string) $token);
    }

    private function update(): ?array
    {
        $id = $this->ui->post('id');
        $role = $this->ui->post('role');
        if ($id === $this->ui->userId() && $role !== 'admin') {
            throw new UserError('You cannot take away your own admin role. Ask another admin.');
        }
        $this->ui->users->update($id, ['role' => in_array($role, Users::ROLES, true) ? $role : 'user', 'mailboxes' => $this->mailboxes()]);
        $this->ui->session->flash('ok', 'Saved. Mailbox changes apply right away, also in connected apps.');
        return null;
    }

    private function remove(): ?array
    {
        $id = $this->ui->post('id');
        if ($id === $this->ui->userId()) {
            throw new UserError('You cannot remove yourself.');
        }
        $name = $this->ui->users->get($id)['name'] ?? '';
        $this->ui->users->remove($id);
        $this->ui->session->endAll($id);
        $this->ui->oauth->revokeUser($id);
        $this->ui->session->flash('ok', 'Removed ' . $name . '. Their apps lost access immediately.');
        return null;
    }

    /** @return array{name: string, url: string} */
    private function link(string $id, string $token): array
    {
        return ['name' => $this->ui->users->get($id)['name'] ?? '', 'url' => $this->ui->url('/invite?t=' . $token)];
    }

    /** @return list<string> posted mailbox addresses that exist */
    private function mailboxes(): array
    {
        $posted = is_array($_POST['mailboxes'] ?? null) ? array_keys($_POST['mailboxes']) : [];
        return array_values(array_intersect(array_map('strval', $posted), array_keys($this->ui->cfg->accounts())));
    }
}
