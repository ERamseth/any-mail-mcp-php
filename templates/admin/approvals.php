<?php /** @var list<array> $items @var array<string, string> $names @var array<string, list<string>> $copies @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $ago */
$kb = fn (int $b) => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
?>
<p class="muted">Claude or ChatGPT wanted to do these things, but a safety rule of the mailbox asks a person first.
  Check recipients and text – an e-mail is sent <b>exactly as shown here</b>, and anything it carries that its reader would not see is listed below its text. Requests expire after 7 days.</p>

<?php if ($items === []): ?>
  <div class="info">Nothing waiting. When a safety rule holds something back, it appears here and Claude tells you.</div>
<?php endif ?>

<?php foreach ($items as $it): $s = $it['summary']; $new = array_map('strtolower', $it['new_recipients'] ?? []); ?>
<div class="approval" id="a-<?= $e($it['id']) ?>">
  <div class="approval-head">
    <b><?= $it['kind'] === 'send' ? 'E-mail from ' . $e($it['account']) : $e($s['description']) ?></b>
    <span class="muted"><?= $e(($names[$it['user']] ?? $it['user_name'] ?? 'Removed person') . ' via ' . $it['app']) ?> · <?= $e($ago((int) $it['created'], 'M j, H:i')) ?></span>
  </div>
  <div class="alert warn small-alert">Held back: <?= $e($it['reason']) ?></div>
  <?php if ($it['kind'] === 'send'): ?>
    <table class="mailhead">
      <?php foreach (['to' => 'To', 'cc' => 'Cc', 'bcc' => 'Bcc'] as $k => $label): if (($s[$k] ?? []) === []) { continue; } ?>
      <tr><th><?= $label ?></th><td><?php foreach ($s[$k] as $addr): ?><span class="addr<?= in_array(strtolower($addr), $new, true) ? ' new' : '' ?>"><?= $e($addr) ?><?= in_array(strtolower($addr), $new, true) ? ' <i>new</i>' : '' ?></span> <?php endforeach ?></td></tr>
      <?php endforeach ?>
      <?php $copy = array_diff($copies[$it['account']] ?? [], array_map('strtolower', $it['recipients'] ?? [])); if ($copy !== []): ?>
      <tr><th>Copy</th><td><?= $e(implode(', ', $copy)) ?> <span class="muted">(a separate e-mail from the instruction address)</span></td></tr>
      <?php endif ?>
      <tr><th>Subject</th><td><?= $e($s['subject']) ?></td></tr>
      <?php if ($s['attachments'] !== []): ?>
      <tr><th>Files</th><td><?= $e(implode(', ', array_map(fn ($a) => $a['name'] . ' (' . $kb((int) $a['size']) . ')', $s['attachments']))) ?></td></tr>
      <?php endif ?>
    </table>
    <?php foreach ($s['warnings'] ?? [] as $w): ?><div class="alert err small-alert">⚠ <?= $e($w) ?></div><?php endforeach ?>
    <pre class="mail-preview"><?= $e($s['text']) ?></pre>
    <?php foreach (['plain' => 'Plain-text version (differs from the text above)', 'unseen' => 'Not visible to the reader, but sent along'] as $k => $label): if (($s[$k] ?? '') !== ''): ?>
    <div class="muted small-label"><?= $label ?></div>
    <pre class="mail-preview extra"><?= $e($s[$k]) ?></pre>
    <?php endif; endforeach ?>
    <?php if (($s['links'] ?? []) !== []): ?>
    <div class="muted small-label">Addresses of links and pictures</div>
    <pre class="mail-preview extra"><?= $e(implode("\n", $s['links'])) ?></pre>
    <?php endif ?>
    <?php if (($s['formatting'] ?? '') !== ''): ?>
    <details class="small-label"><summary class="muted">Formatting (layout attributes of the HTML, <?= number_format(strlen($s['formatting'])) ?> characters)</summary>
      <pre class="mail-preview extra"><?= $e($s['formatting']) ?></pre></details>
    <?php endif ?>
  <?php elseif (($s['messages'] ?? []) !== []): ?>
    <div class="held-messages"><table class="mailhead">
      <?php foreach ($s['messages'] as $m): ?>
      <tr><td><?= $e($m['from']) ?></td><td><?= $e($m['subject'] !== '' ? $m['subject'] : '(no subject)') ?></td><td class="muted"><?= $e(($t = strtotime($m['date'])) ? date('Y-m-d H:i', $t) : '') ?></td></tr>
      <?php endforeach ?>
    </table></div>
  <?php endif ?>
  <form method="post" class="row">
    <?= $ui->csrf() ?><input type="hidden" name="id" value="<?= $e($it['id']) ?>">
    <button name="action" value="approve"><?= $it['kind'] === 'send' ? 'Send now' : 'Approve' ?></button>
    <button name="action" value="discard" class="secondary">Discard</button>
  </form>
</div>
<?php endforeach ?>
