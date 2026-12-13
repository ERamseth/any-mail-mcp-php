<?php /** @var string $mcpUrl @var array<string, array> $accounts @var bool $connected @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */ ?>
<?php if ($accounts === []): ?>
  <?= $view('partials/steps', ['current' => 2]) ?>
  <div class="info">Next: add the mailbox Claude should work with.</div>
  <div class="row"><a class="button" href="<?= $e($ui->url('/admin/account')) ?>">Add mailbox</a></div>
<?php elseif (!$connected): ?>
  <?= $view('partials/steps', ['current' => 3]) ?>
  <h2>Last step: connect Claude or ChatGPT</h2>
  <p>Your connector URL – this is all Claude or ChatGPT needs:</p>
  <code class="big"><?= $e($mcpUrl) ?></code>
  <?= $view('partials/connect-steps', ['base' => $ui->base, 'mcpUrl' => $mcpUrl]) ?>
<?php else: ?>
  <h2>Connector URL</h2>
  <code class="big"><?= $e($mcpUrl) ?></code>
  <details><summary>How to connect another app or device</summary><?= $view('partials/connect-steps', ['base' => $ui->base, 'mcpUrl' => $mcpUrl]) ?></details>
<?php endif ?>

<?php if ($accounts !== []): ?>
<h2>Mailboxes</h2>
<table>
<?php foreach ($accounts as $a): ?>
  <tr>
    <td><a href="<?= $e($ui->url('/admin/account?email=' . rawurlencode($a['email']))) ?>"><?= $e($a['email']) ?></a>
      <?php if ($a['name'] !== ''): ?><div class="muted"><?= $e($a['name']) ?></div><?php endif ?></td>
    <td class="muted"><?= $e(implode(', ', array_keys(array_filter($a['permissions']))) ?: 'read + drafts only') ?></td>
  </tr>
<?php endforeach ?>
</table>
<div class="row"><a class="button secondary" href="<?= $e($ui->url('/admin/account')) ?>">Add another mailbox</a></div>
<?php endif ?>
<?= $view('partials/help-card', ['base' => $ui->base, 'context' => 'Questions about connecting Claude or about what it can do with your mail?']) ?>
