<?php
declare(strict_types=1);

namespace AnyMailMcp;

use AnyMailMcp\Mail\Imap;
use Throwable;

/** Last known health of each mailbox: can we sign in, how many unread messages in INBOX. */
final class MailboxStatus
{
    private readonly FileStore $store;

    public function __construct(private readonly Config $cfg, private readonly Crypto $crypto)
    {
        $this->store = new FileStore($cfg->dataDir . '/status.php');
    }

    /** @return array<string, array{ok: bool, checked: int, unseen: ?int, total: ?int, error: ?string}> */
    public function all(): array
    {
        return $this->store->transaction(fn (array &$d) => $d['mailboxes'] ?? []);
    }

    /** Signs in over IMAP and reads the INBOX counters. */
    public function check(array $account): array
    {
        try {
            $im = new Imap(Account::withSecrets($account, $this->crypto));
            $s = $im->status('INBOX');
            $row = ['ok' => true, 'unseen' => $s['unseen'], 'total' => $s['messages'], 'error' => null];
        } catch (Throwable $e) {
            $row = ['ok' => false, 'unseen' => null, 'total' => null, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        unset($im);
        $this->record($account['email'], $row);
        return $row;
    }

    public function record(string $email, array $row): void
    {
        $row += ['checked' => time()];
        $this->store->transaction(function (array &$d) use ($email, $row): void {
            $d['mailboxes'][$email] = $row;
            $d['mailboxes'] = array_intersect_key($d['mailboxes'], $this->cfg->accounts());
        });
    }

    /** Checks every mailbox; with $onlyMissing just those never checked so far. */
    public function checkAll(bool $onlyMissing = false): void
    {
        $known = $this->all();
        foreach ($this->cfg->accounts() as $email => $acc) {
            if (!$onlyMissing || !isset($known[$email])) {
                $this->check($acc);
            }
        }
    }
}
