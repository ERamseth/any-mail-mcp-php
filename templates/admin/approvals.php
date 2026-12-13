<?php /** @var list<array> $items @var array<string, string> $names @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$ago = function (int $t): string {
    $d = time() - $t;
    return match (true) { $d < 90 => 'just now', $d < 3600 => round($d / 60) . ' min ago', $d < 86400 => round($d / 3600) . ' h ago', default => date('M j, H:i', $t) };
};
$kb = fn (int $b) => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
?>
<p class="muted">Claude or ChatGPT wanted to do these things, but a safety rule of the mailbox asks a person first.
  Check recipients and text – an e-mail is sent <b>exactly as shown here</b>. Requests expire after 7 days.</p>

<?php if ($items === []): ?>
  <div class="info">Nothing waiting. When a safety rule holds something back, it appears here and Claude tells you.</div>
<?php endif ?>

<?php foreach ($items as $it): $s = $it['summary']; $new = array_map('strtolower', $it['new_recipients'] ?? []); ?>
<div class="approval" id="a-<?= $e($it['id']) ?>">
  <div class="approval-head">
    <b><?= $it['kind'] === 'send' ? 'E-mail from ' . $e($it['account']) : $e($s['description']) ?></b>
    <span class="muted"><?= $e(($names[$it['user']] ?? $it['user_name'] ?? 'Removed person') . ' via ' . $it['app']) ?> · <?= $e($ago((int) $it['created'])) ?></span>
  </div>
  <div class="alert warn small-alert">Held back: <?= $e($it['reason']) ?></div>
  <?php if ($it['kind'] === 'send'): ?>
    <table class="mailhead">
      <?php foreach (['to' => 'To', 'cc' => 'Cc', 'bcc' => 'Bcc'] as $k => $label): if (($s[$k] ?? []) === []) { continue; } ?>
      <tr><th><?= $label ?></th><td><?php foreach ($s[$k] as $addr): ?><span class="addr<?= in_array(strtolower($addr), $new, true) ? ' new' : '' ?>"><?= $e($addr) ?><?= in_array(strtolower($addr), $new, true) ? ' <i>new</i>' : '' ?></span> <?php endforeach ?></td></tr>
      <?php endforeach ?>
      <tr><th>Subject</th><td><?= $e($s['subject']) ?></td></tr>
      <?php if ($s['attachments'] !== []): ?>
      <tr><th>Files</th><td><?= $e(implode(', ', array_map(fn ($a) => $a['name'] . ' (' . $kb((int) $a['size']) . ')', $s['attachments']))) ?></td></tr>
      <?php endif ?>
    </table>
    <?php foreach ($s['warnings'] ?? [] as $w): ?><div class="alert err small-alert">⚠ <?= $e($w) ?></div><?php endforeach ?>
    <pre class="mail-preview"><?= $e($s['text']) ?></pre>
  <?php endif ?>
  <form method="post" class="row">
    <?= $ui->csrf() ?><input type="hidden" name="id" value="<?= $e($it['id']) ?>">
    <button name="action" value="approve"><?= $it['kind'] === 'send' ? 'Send now' : 'Approve' ?></button>
    <button name="action" value="discard" class="secondary">Discard</button>
  </form>
</div>
<?php endforeach ?>
