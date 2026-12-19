<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * What the connected AI apps did: one entry per tool call, newest last, kept for 90 days (max 2000 entries).
 * Message bodies are never logged; details are a short human-readable line (folder, recipients, subject ...).
 */
final class ActivityLog
{
    private const MAX = 2000;
    private const KEEP_SECONDS = 90 * 86400;
    public const LABELS = [
        'list_folders' => 'Listed folders', 'list_messages' => 'Searched', 'read_message' => 'Read', 'get_thread' => 'Read conversation',
        'get_attachment' => 'Opened attachment', 'set_flags' => 'Marked', 'move_messages' => 'Moved', 'delete_messages' => 'Deleted',
        'save_draft' => 'Saved draft', 'send_draft' => 'Sent draft', 'send_message' => 'Sent', 'reply_message' => 'Replied',
        'forward_message' => 'Forwarded', 'respond_invite' => 'Answered invitation', 'create_folder' => 'Created folder',
        'rename_folder' => 'Renamed folder', 'delete_folder' => 'Deleted folder',
    ];
    public const READ_TOOLS = ['list_accounts', 'list_folders', 'list_messages', 'read_message', 'get_thread', 'get_attachment'];

    private readonly FileStore $store;

    public function __construct(private readonly string $dataDir)
    {
        $this->store = new FileStore($dataDir . '/activity.php');
    }

    /** Logs one tool call and counts it for the statistics (see Stats). */
    public function add(string $app, string $tool, ?string $account, string $details, ?string $error, ?string $user = null, ?string $userName = null, bool $sent = false): void
    {
        (new Stats($this->dataDir))->record($user, $userName, mb_substr($app, 0, 80), $account, $tool, $error !== null, $sent);
        $entry = ['t' => time(), 'user' => $user, 'name' => $userName, 'app' => mb_substr($app, 0, 80), 'tool' => $tool, 'account' => $account,
            'details' => mb_substr($details, 0, 300), 'error' => $error === null ? null : mb_substr($error, 0, 300)];
        $this->store->transaction(function (array &$d) use ($entry): void {
            $d['entries'][] = $entry;
            $cut = time() - self::KEEP_SECONDS;
            $d['entries'] = array_slice(array_values(array_filter($d['entries'], fn ($e) => $e['t'] >= $cut)), -self::MAX);
        });
    }

    /** @return list<array> newest first */
    public function recent(?string $account = null, bool $changesOnly = false, int $limit = 200, ?string $user = null): array
    {
        $all = $this->store->read()['entries'] ?? [];
        $out = [];
        for ($i = count($all) - 1; $i >= 0 && count($out) < $limit; $i--) {
            $e = $all[$i] + ['user' => null];
            if (($account === null || $e['account'] === $account) && ($user === null || $e['user'] === $user)
                && (!$changesOnly || !in_array($e['tool'], self::READ_TOOLS, true))) {
                $out[] = $e;
            }
        }
        return $out;
    }

    /** @return array<string, int> account => time of its latest activity */
    public function lastUse(): array
    {
        $out = [];
        foreach (($this->store->read()['entries'] ?? []) as $e) {
            if ($e['account'] !== null && $e['error'] === null) {
                $out[$e['account']] = $e['t'];
            }
        }
        return $out;
    }

    /** Short description of a tool call for the log, from its arguments and result. */
    public static function describe(string $tool, array $a, ?array $result): string
    {
        $folder = (string) ($a['folder'] ?? 'INBOX');
        $uids = isset($a['uids']) && is_array($a['uids']) ? count($a['uids']) . ' messages' : (isset($a['uid']) ? 'message #' . $a['uid'] : '');
        $subject = is_string($a['subject'] ?? null) ? $a['subject'] : (is_string($result['subject'] ?? null) ? $result['subject'] : null);
        $parts = match ($tool) {
            'list_folders' => [],
            'list_messages' => [$folder, self::filters($a)],
            'read_message', 'get_thread', 'get_attachment' => [$folder, $uids, $subject !== null ? '"' . $subject . '"' : ''],
            'set_flags' => [$folder, $uids, implode(', ', array_map(
                fn ($k) => ($a[$k] ? '' : 'not ') . ['seen' => 'read', 'flagged' => 'flagged', 'answered' => 'answered'][$k],
                array_keys(array_intersect_key($a, ['seen' => 1, 'flagged' => 1, 'answered' => 1])),
            ))],
            'move_messages' => [$uids, $folder . ' → ' . ($a['target_folder'] ?? '')],
            'delete_messages' => [$folder, $uids, !empty($a['permanent']) ? 'permanently' : 'to trash'],
            'save_draft', 'send_message' => ['to: ' . ($a['to'] ?? '–'), $subject !== null ? '"' . $subject . '"' : ''],
            'send_draft' => ['draft #' . ($a['uid'] ?? '')],
            'reply_message', 'forward_message', 'respond_invite' => [$folder, $uids,
                isset($a['response']) ? (string) $a['response'] : '', isset($a['to']) ? 'to: ' . $a['to'] : '',
                ($a['send'] ?? false) === true ? 'sent' : 'as draft'],
            'create_folder', 'delete_folder' => [(string) ($a['folder'] ?? '')],
            'rename_folder' => [($a['folder'] ?? '') . ' → ' . ($a['new_name'] ?? '')],
            'mark_instruction_done' => [$folder, $uids],
            default => [],
        };
        if (($result['pending_approval'] ?? false) === true) {
            $parts[] = 'waiting for approval';
        }
        return implode(' · ', array_filter(array_map('strval', $parts), fn ($p) => $p !== ''));
    }

    private static function filters(array $a): string
    {
        $out = [];
        foreach (['from', 'to', 'cc', 'subject', 'text', 'body', 'since', 'before'] as $k) {
            if (isset($a[$k]) && is_string($a[$k])) {
                $out[] = $k . ': ' . $a[$k];
            }
        }
        foreach (['unseen' => 'unread', 'flagged' => 'flagged', 'answered' => 'answered'] as $k => $label) {
            if (isset($a[$k])) {
                $out[] = ($a[$k] ? '' : 'not ') . $label;
            }
        }
        return implode(', ', $out);
    }
}
