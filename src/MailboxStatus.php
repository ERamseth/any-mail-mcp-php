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
        return $this->store->read()['mailboxes'] ?? [];
    }

    /** Signs in over IMAP and reads the INBOX counters. */
    public function check(array $account): array
    {
        $inbox = $error = null;
        try {
            $im = new Imap(Account::withSecrets($account, $this->crypto));
            $im->mailbox(); // connects and signs in; throws on failure (status() alone would hide that)
            $inbox = $im->status('INBOX');
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
        return $this->record($account['email'], $inbox, $error);
    }

    /**
     * Stores the result of a check: the INBOX counters (see Imap::status()), or why it failed.
     * @param ?array{messages: ?int, unseen: ?int} $inbox
     */
    public function record(string $email, ?array $inbox, ?string $error): array
    {
        $row = ['ok' => $error === null, 'unseen' => $inbox['unseen'] ?? null, 'total' => $inbox['messages'] ?? null,
            'error' => $error !== null ? mb_substr($error, 0, 200) : null, 'checked' => time()];
        $this->store->transaction(function (array &$d) use ($email, $row): void {
            $d['mailboxes'][$email] = $row;
            $d['mailboxes'] = array_intersect_key($d['mailboxes'], $this->cfg->accounts());
        });
        return $row;
    }
}
