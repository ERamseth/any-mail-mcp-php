<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * Actions the AI asked for that wait for a person: e-mails to new recipients, more e-mails than the hourly limit,
 * large or permanent deletions. One file per item in <data>/approvals/ (e-mails can be large).
 *
 * Item: id, created, expires, user, user_name, app, account, kind (send|tool), reason, summary
 *   send: message (exact MIME as it will be stored in Sent, incl. Bcc), recipients, new_recipients, draft {folder, uid}|null
 *   tool: tool, args
 * An approved e-mail is sent exactly as shown – the AI cannot change it afterwards.
 */
final class Approvals
{
    public const TTL = 7 * 86400;

    private readonly string $dir;

    public function __construct(string $dataDir)
    {
        $this->dir = $dataDir . '/approvals';
    }

    public function add(array $item): string
    {
        $id = bin2hex(random_bytes(12));
        $item = ['id' => $id, 'created' => time(), 'expires' => time() + self::TTL] + $item;
        (new FileStore($this->dir . '/' . $id . '_' . preg_replace('/[^a-z0-9]/', '', (string) $item['user']) . '.php'))
            ->transaction(function (array &$d) use ($item): void {
                $d = $item;
            });
        return $id;
    }

    public function get(string $id): ?array
    {
        $file = $this->file($id);
        return $file === null ? null : $this->load($file);
    }

    /**
     * Takes an item out of the queue (so two clicks cannot send twice); null if it is gone already.
     */
    public function take(string $id): ?array
    {
        $file = $this->file($id);
        $item = $file === null ? null : $this->load($file);
        if ($item === null || !(new FileStore($file))->delete()) {
            return null;
        }
        return $item;
    }

    public function remove(string $id): void
    {
        $file = $this->file($id);
        if ($file !== null) {
            (new FileStore($file))->delete();
        }
    }

    /** @return list<array> newest first; for one person, or all (admins) */
    public function list(?string $user = null): array
    {
        $out = [];
        foreach ($this->files($user) as $f) {
            $item = $this->load($f);
            if ($item !== null) {
                $out[] = $item;
            }
        }
        usort($out, fn ($a, $b) => $b['created'] <=> $a['created']);
        return $out;
    }

    /** Cheap count for the menu badge: file names only, nothing is read. */
    public function count(?string $user = null): int
    {
        return count(array_filter($this->files($user), fn ($f) => (int) @filemtime($f) > time() - self::TTL));
    }

    /** @return list<string> files of one person or everyone (name: <id>_<person>.php) */
    private function files(?string $user): array
    {
        $who = $user === null ? '*' : preg_replace('/[^a-z0-9]/', '', $user);
        return glob($this->dir . '/' . str_repeat('[0-9a-f]', 24) . '_' . $who . '.php') ?: [];
    }

    /** The item stored in $file; null (and the file removed) when it has expired. */
    private function load(string $file): ?array
    {
        $item = (new FileStore($file))->transaction(fn (array &$d) => $d);
        if (($item['expires'] ?? 0) < time()) {
            (new FileStore($file))->delete();
            return null;
        }
        return $item === [] ? null : $item;
    }

    private function file(string $id): ?string
    {
        if (!preg_match('/^[a-f0-9]{24}$/D', $id)) {
            return null;
        }
        return (glob($this->dir . '/' . $id . '_*.php') ?: [null])[0];
    }
}
