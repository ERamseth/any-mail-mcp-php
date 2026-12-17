<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\MessageQuery;
use Illuminate\Support\Collection;

/** Fetches messages by known UIDs in one request; the library's own get() and find() look the UIDs up on the server first. */
final class UidQuery extends MessageQuery
{
    /** @param list<int> $uids of the selected folder; UIDs that do not exist are left out */
    public function byUids(array $uids): MessageCollection
    {
        return $this->load(new Collection($uids));
    }
}
