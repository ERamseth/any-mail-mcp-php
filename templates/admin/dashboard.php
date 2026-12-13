<?php /** @var string $mcpUrl @var array<string, array> $accounts @var array<string, array> $status @var array<string, int> $lastUse @var bool $connected @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */
$ago = function (?int $t): string {
    if ($t === null) { return 'never'; }
    $d = time() - $t;
    return match (true) { $d < 90 => 'just now', $d < 3600 => round($d / 60) . ' min ago', $d < 86400 => round($d / 3600) . ' h ago', default => date('M j', $t) };
};
$perm = fn (array $a) => implode(', ', array_keys(array_filter($a['permissions']))) ?: 'read + drafts only';
?>
<?php if ($accounts === []): ?>
  <?= $view('partials/steps', ['current' => 2]) ?>
  <div class="info">Next: add the mailbox Claude should work with. You can add as many as you like – e.g. <code>info@</code>, <code>support@</code> and your personal address.</div>
  <div class="row"><a class="button" href="<?= $e($ui->url('/admin/account')) ?>">Add mailbox</a></div>
<?php elseif (!$connected): ?>
  <?= $view('partials/steps', ['current' => 3]) ?>
  <h2>Last step: connect Claude or ChatGPT</h2>
  <p>Your connector URL – this is all Claude or ChatGPT needs. One connection gives access to all your mailboxes below.</p>
  <code class="big"><?= $e($mcpUrl) ?></code>
  <?= $view('partials/connect-steps', ['base' => $ui->base, 'mcpUrl' => $mcpUrl]) ?>
<?php endif ?>

<?php if ($accounts !== []): ?>
<div class="section-head">
  <h2>Your mailboxes <span class="count"><?= count($accounts) ?></span></h2>
  <form method="post" class="inline"><?= $ui->csrf() ?><button class="secondary small" name="action" value="check">Check all now</button></form>
</div>
<p class="muted">Claude sees all of them and picks the right one ("check support@ for open questions"). Permissions are set per mailbox.</p>
<div class="mailboxes">
<?php foreach ($accounts as $email => $a): $s = $status[$email] ?? null; ?>
  <div class="mailbox">
    <div class="mb-head">
      <span class="dot <?= $s === null ? 'unknown' : ($s['ok'] ? 'ok' : 'bad') ?>" title="<?= $s === null ? 'not checked yet' : ($s['ok'] ? 'connection works' : 'connection failed') ?>"></span>
      <a class="mb-email" href="<?= $e($ui->url('/admin/account?email=' . rawurlencode($email))) ?>"><?= $e($email) ?></a>
      <?php if ($s !== null && $s['ok'] && $s['unseen'] !== null): ?><span class="badge"><?= (int) $s['unseen'] ?> unread</span><?php endif ?>
    </div>
    <?php if ($a['name'] !== ''): ?><div class="muted"><?= $e($a['name']) ?></div><?php endif ?>
    <?php if ($s !== null && !$s['ok']): ?><div class="err-text"><?= $e($s['error'] ?? 'Connection failed') ?></div><?php endif ?>
    <div class="mb-meta muted">
      May: <?= $e($perm($a)) ?><br>
      Last used by AI: <?= $e($ago($lastUse[$email] ?? null)) ?> · checked <?= $e($ago($s['checked'] ?? null)) ?><br>
      Signature: <?= $a['signature']['text'] !== null || $a['signature']['html'] !== null || $a['signature']['variants'] !== [] ? 'yes' : 'none' ?>
    </div>
    <div class="mb-links">
      <a href="<?= $e($ui->url('/admin/account?email=' . rawurlencode($email))) ?>">Settings</a>
      <a href="<?= $e($ui->url('/admin/signature?email=' . rawurlencode($email))) ?>">Signature</a>
      <a href="<?= $e($ui->url('/admin/activity?account=' . rawurlencode($email))) ?>">Activity</a>
    </div>
  </div>
<?php endforeach ?>
  <a class="mailbox add" href="<?= $e($ui->url('/admin/account')) ?>"><span>+</span>Add another mailbox</a>
</div>

<?php if ($connected): ?>
<h2>Connector URL</h2>
<p class="muted">One URL for all mailboxes.</p>
<code class="big"><?= $e($mcpUrl) ?></code>
<details><summary>How to connect another app or device</summary><?= $view('partials/connect-steps', ['base' => $ui->base, 'mcpUrl' => $mcpUrl]) ?></details>
<?php endif ?>
<?php endif ?>
<?= $view('partials/help-card', ['base' => $ui->base, 'context' => 'Questions about connecting Claude or about what it can do with your mail?']) ?>
