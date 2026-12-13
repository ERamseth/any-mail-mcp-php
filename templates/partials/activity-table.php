<?php /** @var list<array> $entries @var bool $showAccount @var array<string, string> $names person names to show (empty: don't) @var Closure $e */
$names ??= [];
$labels = [
    'list_folders' => 'Listed folders', 'list_messages' => 'Searched', 'read_message' => 'Read', 'get_thread' => 'Read conversation',
    'get_attachment' => 'Opened attachment', 'set_flags' => 'Marked', 'move_messages' => 'Moved', 'delete_messages' => 'Deleted',
    'save_draft' => 'Saved draft', 'send_draft' => 'Sent draft', 'send_message' => 'Sent', 'reply_message' => 'Replied',
    'forward_message' => 'Forwarded', 'respond_invite' => 'Answered invitation', 'create_folder' => 'Created folder',
    'rename_folder' => 'Renamed folder', 'delete_folder' => 'Deleted folder',
];
$strong = ['send_message', 'send_draft', 'delete_messages', 'delete_folder'];
?>
<?php if ($entries === []): ?>
<p class="muted">Nothing yet. Every action an AI app takes in your mailboxes appears here.</p>
<?php else: ?>
<table class="log">
<?php foreach ($entries as $x): ?>
  <tr<?= $x['error'] !== null ? ' class="failed"' : '' ?>>
    <td class="muted nowrap"><?= $e(date('M j, H:i', $x['t'])) ?></td>
    <td><b<?= in_array($x['tool'], $strong, true) || ($x['tool'] === 'reply_message' || $x['tool'] === 'forward_message') && str_ends_with($x['details'], 'sent') ? ' class="strong"' : '' ?>><?= $e($labels[$x['tool']] ?? $x['tool']) ?></b>
      <?php if ($x['details'] !== ''): ?><span class="muted"> · <?= $e($x['details']) ?></span><?php endif ?>
      <?php if ($x['error'] !== null): ?><div class="err-text">Failed: <?= $e($x['error']) ?></div><?php endif ?></td>
    <td class="muted"><?= $showAccount && $x['account'] ? $e($x['account']) . '<br>' : '' ?><?= $names !== [] && isset($x['user']) ? $e(($names[$x['user']] ?? $x['name'] ?? 'removed person') . ' via ') : '' ?><?= $e($x['app']) ?></td>
  </tr>
<?php endforeach ?>
</table>
<?php endif ?>
