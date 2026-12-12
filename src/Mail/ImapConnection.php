<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use DirectoryTree\ImapEngine\Connection\ImapConnection as BaseConnection;
use DirectoryTree\ImapEngine\Support\Str;

/** Adds UID EXPUNGE (RFC 4315), so only our own messages are expunged, never others marked \Deleted. */
final class ImapConnection extends BaseConnection
{
    public function uidExpunge(array $uids): void
    {
        $this->send('UID EXPUNGE', [Str::set($uids)], $tag);
        $this->assertTaggedResponse($tag);
    }
}
