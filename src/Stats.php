<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * Usage counters for the statistics page: one counter per day, person, app, mailbox and action,
 * kept for 400 days. Small and independent of the activity log (which keeps details, but fewer).
 */
final class Stats
{
    private const KEEP_DAYS = 400;
    public const CHANGE_TOOLS = ['set_flags', 'move_messages', 'delete_messages', 'create_folder', 'rename_folder', 'delete_folder'];
    public const WRITE_TOOLS = ['save_draft', 'send_draft', 'send_message', 'reply_message', 'forward_message', 'respond_invite'];

    private readonly FileStore $store;

    public function __construct(string $dataDir)
    {
        $this->store = new FileStore($dataDir . '/stats.php');
    }

    public function record(?string $user, ?string $userName, string $app, ?string $account, string $tool, bool $failed, bool $sent): void
    {
        $day = date('Y-m-d');
        $key = implode("\t", [$user ?? '', $app, $account ?? '', $tool]);
        $this->store->transaction(function (array &$d) use ($day, $key, $failed, $sent, $user, $userName): void {
            $c = &$d['days'][$day][$key];
            $c = [($c[0] ?? 0) + 1, ($c[1] ?? 0) + ($failed ? 1 : 0), ($c[2] ?? 0) + ($sent ? 1 : 0)];
            unset($c);
            if ($user !== null && $userName !== null) {
                $d['names'][$user] = $userName; // keeps names of people who were removed later
            }
            if (count($d['days']) > self::KEEP_DAYS) {
                ksort($d['days']);
                $d['days'] = array_slice($d['days'], -self::KEEP_DAYS, null, true);
            }
        });
    }

    /**
     * Totals for the last $days days (today included), optionally for one person only.
     * @return array{days: array<string, array{all: int, changes: int}>, totals: array, people: array, apps: array, mailboxes: array, tools: array, names: array}
     */
    public function summary(int $days, ?string $onlyUser = null): array
    {
        $raw = $this->store->transaction(fn (array &$d) => $d);
        $out = ['days' => [], 'people' => [], 'apps' => [], 'mailboxes' => [], 'tools' => [], 'names' => $raw['names'] ?? [],
            'totals' => ['actions' => 0, 'reads' => 0, 'writes' => 0, 'sent' => 0, 'changes' => 0, 'failed' => 0, 'people' => 0, 'mailboxes' => 0, 'active_days' => 0]];
        for ($i = $days - 1; $i >= 0; $i--) {
            $out['days'][date('Y-m-d', strtotime("-$i days"))] = ['all' => 0, 'changes' => 0];
        }
        $blank = ['actions' => 0, 'reads' => 0, 'writes' => 0, 'sent' => 0, 'changes' => 0, 'failed' => 0, 'last' => null];
        foreach ($raw['days'] ?? [] as $day => $counters) {
            if (!isset($out['days'][$day])) {
                continue;
            }
            foreach ($counters as $key => [$n, $failed, $sent]) {
                [$user, $app, $account, $tool] = explode("\t", (string) $key) + ['', '', '', ''];
                if ($onlyUser !== null && $user !== $onlyUser) {
                    continue;
                }
                $kind = in_array($tool, self::WRITE_TOOLS, true) ? 'writes' : (in_array($tool, self::CHANGE_TOOLS, true) ? 'changes' : 'reads');
                $out['days'][$day]['all'] += $n;
                $out['days'][$day]['changes'] += $kind === 'reads' ? 0 : $n;
                foreach (['people' => $user, 'apps' => $app, 'mailboxes' => $account] as $dim => $k) {
                    if ($k === '') {
                        continue;
                    }
                    $row = &$out[$dim][$k];
                    $row ??= $blank;
                    $row['actions'] += $n;
                    $row[$kind] += $n;
                    $row['sent'] += $sent;
                    $row['failed'] += $failed;
                    $row['last'] = max((string) $row['last'], $day);
                    unset($row);
                }
                $out['tools'][$tool] = ($out['tools'][$tool] ?? 0) + $n;
                $out['totals']['actions'] += $n;
                $out['totals'][$kind] += $n;
                $out['totals']['sent'] += $sent;
                $out['totals']['failed'] += $failed;
            }
        }
        foreach (['people', 'apps', 'mailboxes'] as $dim) {
            uasort($out[$dim], fn ($a, $b) => $b['actions'] <=> $a['actions']);
        }
        arsort($out['tools']);
        $out['totals']['people'] = count($out['people']);
        $out['totals']['mailboxes'] = count($out['mailboxes']);
        $out['totals']['active_days'] = count(array_filter($out['days'], fn ($x) => $x['all'] > 0));
        return $out;
    }
}
