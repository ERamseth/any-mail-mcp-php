<?php
/** @var array<string, array> $clients @var array<string, array> $tokens @var ?string $newToken @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$date = fn (?int $t) => $t ? date('Y-m-d H:i', $t) : '–';
$button = fn (array $fields, string $label) => '<form method="post" class="inline">' . $ui->csrf()
    . implode('', array_map(fn ($k, $v) => '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">', array_keys($fields), $fields))
    . '<button class="danger">' . $e($label) . '</button></form>';
?>
<h2>Connected apps</h2>
<p class="muted">Apps that signed in with the admin password (OAuth).</p>
<?php if ($clients === []): ?>
<p class="muted">None yet.</p>
<?php else: ?>
<table>
<?php foreach ($clients as $id => $c): ?>
  <tr>
    <td><?= $e($c['name']) ?><div class="muted"><?= $e($c['redirect_host']) ?></div></td>
    <td class="muted">added <?= $date($c['created']) ?><br>used <?= $date($c['last_used']) ?></td>
    <td><?= $button(['action' => 'revoke', 'id' => $id], 'Remove') ?></td>
  </tr>
<?php endforeach ?>
</table>
<?php endif ?>

<h2>Access tokens</h2>
<p class="muted">For clients without OAuth support. Send as header <code>Authorization: Bearer &lt;token&gt;</code>.</p>
<?php if ($newToken): ?>
<div class="alert ok">New token – copy it now, it is shown only once:</div>
<code class="big"><?= $e($newToken) ?></code>
<?php endif ?>
<?php if ($tokens !== []): ?>
<table>
<?php foreach ($tokens as $hash => $t): ?>
  <tr>
    <td><?= $e($t['name'] ?? 'token') ?></td>
    <td class="muted">created <?= $date((int) ($t['created'] ?? 0)) ?></td>
    <td><?= $button(['action' => 'delete_token', 'id' => (string) $hash], 'Delete') ?></td>
  </tr>
<?php endforeach ?>
</table>
<?php endif ?>
<form method="post" class="row">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="create_token">
  <input name="name" placeholder="Name, e.g. n8n" maxlength="60" style="flex:1">
  <button>Create token</button>
</form>
