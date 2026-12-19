<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\ActivityLog;
use AnyMailMcp\Approvals;
use AnyMailMcp\Crypto;
use AnyMailMcp\Mail\Instructions;
use AnyMailMcp\Mail\Outbox;
use AnyMailMcp\Mail\SendGuard;
use AnyMailMcp\Tools;
use Throwable;

/**
 * What the AI asked for and a safety rule held back. The person who asked (or an admin) sends or discards it.
 * Approved items run with the permissions of the person who asked – an admin approving does not widen them.
 */
final class ApprovalsPage
{
    public function __construct(private readonly Ui $ui)
    {
    }

    public function handle(): never
    {
        $ui = $this->ui;
        $queue = new Approvals($ui->cfg->dataDir);
        if ($ui->isPost()) {
            $id = $ui->post('id');
            $item = $queue->get($id);
            if ($item === null || (!$ui->isAdmin() && $item['user'] !== $ui->userId())) {
                $ui->session->flash('warn', 'This request is gone – it was handled already or expired.');
                $ui->redirect('/admin/approvals');
            }
            if ($ui->post('action') === 'discard') {
                $queue->take($id);
                $ui->session->flash('ok', $item['kind'] === 'send' ? 'Discarded – the e-mail was not sent.' : 'Discarded – nothing was changed.');
                $ui->redirect('/admin/approvals');
            }
            if ($ui->post('action') === 'approve' && ($item = $queue->take($id)) !== null) {
                $this->run($item, $queue);
            }
            $ui->redirect('/admin/approvals');
        }
        $items = $queue->list($ui->isAdmin() ? null : $ui->userId());
        // The instructors who get a copy of each e-mail once it is sent (see Mail\Instructions::copiesFor()).
        $accounts = $ui->cfg->accounts();
        foreach ($items as &$it) {
            $acc = $accounts[$it['account']] ?? null;
            $it['copies'] = $acc !== null && $it['kind'] === 'send' ? Instructions::copiesFor($acc, $it['recipients'] ?? []) : [];
        }
        unset($it);
        $ui->page('Approvals', 'approvals', ['items' => $items, 'names' => $ui->userNames()]);
    }

    private function run(array $item, Approvals $queue): void
    {
        $ui = $this->ui;
        $requester = $ui->users->get($item['user']);
        $approver = $ui->user()['name'] ?? 'someone';
        $isSend = $item['kind'] === 'send';
        $error = null;
        $changed = null;
        $r = [];
        try {
            if ($requester === null) {
                throw new \RuntimeException('The person who asked for this no longer exists.');
            }
            // No guard: a person approved it. Mailbox access is still checked for the person who asked.
            $tools = Tools::create($ui->cfg, new Crypto($ui->cfg->dataDir), $ui->base, $requester);
            $acc = $tools->mail()->account($item['account']);
            if ($isSend) {
                $guard = new SendGuard($ui->cfg, $tools->mail(), ['id' => $item['user'], 'name' => null, 'app' => null], $ui->base);
                $r = $tools->outbox()->sendApproved($acc, $item, $guard);
                $error = Outbox::failure($r);
            } elseif (($changed = $tools->heldChanged($item)) !== null) {
                $error = $changed;
            } else {
                $r = $tools->call($item['tool'], $item['args']);
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
        $tool = $isSend ? 'send_message' : $item['tool'];
        $details = $isSend
            ? ActivityLog::describe($tool, ['to' => implode(', ', $item['recipients']), 'subject' => (string) $item['summary']['subject']], null)
            : $item['summary']['description'];
        (new ActivityLog($ui->cfg->dataDir))->add($item['app'] . ', approved by ' . $approver, $tool, $item['account'],
            $details, $error, $item['user'], $item['user_name'] ?? null, $isSend && $error === null);
        if ($isSend && array_key_exists('sent', $r) && $r['sent'] === null) {
            // The server may well have delivered it: putting it back would invite sending it twice.
            $ui->session->flash('warn', 'Unclear whether the e-mail went out (' . $error . '). Do not send it again before checking '
                . 'the Sent folder or asking the recipient. It was removed from the approvals.');
            return;
        }
        if ($changed !== null) {
            $ui->session->flash('err', $changed); // not kept: it would never match again
            return;
        }
        if ($error !== null) {
            unset($item['id'], $item['created'], $item['expires']);
            $queue->add($item); // keep it, so it can be tried again
            $ui->session->flash('err', 'Failed: ' . $error);
            return;
        }
        $ui->session->flash('ok', $isSend
            ? 'Sent to ' . implode(', ', $item['recipients']) . '.' . (isset($r['warning']) ? ' ' . $r['warning'] : '')
            : 'Done: ' . $item['summary']['description'] . '.');
    }
}
