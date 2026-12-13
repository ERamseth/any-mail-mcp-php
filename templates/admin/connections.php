<?php
/** @var list<array> $clients @var array<string, array> $tokens @var ?string $newToken @var array<string, string> $names @var bool $showPerson @var string $mcpUrl
 *  @var ?array<string, string> $manual @var ?string $manualError @var string $callback
 *  @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$date = fn (?int $t) => $t ? date('Y-m-d H:i', $t) : '–';
$button = fn (array $fields, string $label) => '<form method="post" class="inline">' . $ui->csrf()
    . implode('', array_map(fn ($k, $v) => '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">', array_keys($fields), $fields))
    . '<button class="danger">' . $e($label) . '</button></form>';
$who = fn (string $id) => $showPerson ? '<div class="muted">' . $e($names[$id] ?? 'removed person') . '</div>' : '';
?>
<p class="muted">Connector URL for Claude and ChatGPT: <code><?= $e($mcpUrl) ?></code> – <a href="<?= $e($ui->url('/help')) ?>#connect">how to connect</a></p>
<h2>Connected apps</h2>
<p class="muted"><?= $showPerson ? 'Apps people signed in to with their login (OAuth).' : 'Apps you signed in to with your login (OAuth).' ?></p>
<?php if ($clients === []): ?>
<p class="muted">None yet.</p>
<?php else: ?>
<table>
<?php foreach ($clients as $c): ?>
  <tr>
    <td><?= $e($c['name']) ?><div class="muted"><?= $e($c['redirect_host']) ?></div></td>
    <td><?= $who($c['user']) ?></td>
    <td class="muted">used <?= $date($c['last_used']) ?></td>
    <td><?= $button(['action' => 'revoke', 'id' => $c['id'], 'user' => $c['user']], 'Sign out') ?></td>
  </tr>
<?php endforeach ?>
</table>
<?php endif ?>

<details id="manual"<?= $manual !== null || $manualError !== null ? ' open' : '' ?>>
<summary>ChatGPT says "Couldn't discover OAuth settings"? Set it up by hand</summary>
<p class="muted">Some hosters' firewalls block the requests ChatGPT uses to set itself up automatically (it identifies itself as <code>aiohttp</code>). Using the connector afterwards works fine. So: in ChatGPT, open the connector's <i>OAuth advanced settings</i>, copy the <b>Callback URL</b> shown there and paste it here.</p>
<?php if ($manualError !== null): ?><div class="alert err"><?= $e($manualError) ?></div><?php endif ?>
<?php if ($manual === null): ?>
<form method="post" action="<?= $e($ui->url('/admin/connections')) ?>#manual" class="row">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="manual_client">
  <input name="callback" value="<?= $e($callback) ?>" placeholder="https://chatgpt.com/connector/oauth/…" maxlength="500" style="flex:1" required>
  <button>Create settings</button>
</form>
<?php else: ?>
<div class="alert ok">Done. Enter these values in ChatGPT: registration method <b>User-Defined OAuth Client</b>, leave the client secret empty, switch <b>PKCE on</b> and <b>OIDC off</b>.</div>
<table class="copy-table">
<?php foreach ($manual as $label => $value): ?>
  <tr><td><?= $e($label) ?></td><td><code><?= $e($value) ?></code></td><td><button type="button" class="secondary small copy" data-copy="<?= $e($value) ?>" hidden>Copy</button></td></tr>
<?php endforeach ?>
</table>
<p class="muted">The callback URL changes when you start over in ChatGPT – then create new settings here.</p>
<script src="<?= $e($ui->url('/assets/copy.js')) ?>" defer></script>
<?php endif ?>
</details>

<h2>Access tokens</h2>
<p class="muted">For tools without OAuth (n8n, scripts). Send as header <code>Authorization: Bearer &lt;token&gt;</code>. A token sees the same mailboxes as its owner.</p>
<?php if ($newToken): ?>
<div class="alert ok">New token – copy it now, it is shown only once:</div>
<code class="big"><?= $e($newToken) ?></code>
<?php endif ?>
<?php if ($tokens !== []): ?>
<table>
<?php foreach ($tokens as $hash => $t): ?>
  <tr>
    <td><?= $e($t['name'] ?? 'token') ?></td>
    <td><?= $who((string) ($t['user'] ?? AnyMailMcp\Users::LEGACY_ADMIN)) ?></td>
    <td class="muted">created <?= $date((int) ($t['created'] ?? 0)) ?><?php $x = (int) ($t['expires'] ?? 0); ?>
      <?= $x === 0 ? '· no expiry' : ($x < time() ? '· <span class="err-text">expired</span>' : '· valid until ' . $e(date('M j, Y', $x))) ?></td>
    <td><?= $button(['action' => 'delete_token', 'id' => (string) $hash], 'Delete') ?></td>
  </tr>
<?php endforeach ?>
</table>
<?php endif ?>
<form method="post" class="row">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="create_token">
  <input name="name" placeholder="Name, e.g. n8n" maxlength="60" style="flex:1">
  <select name="days" aria-label="Valid for" style="width:auto">
    <option value="90">valid 90 days</option><option value="30">valid 30 days</option><option value="365">valid 1 year</option><option value="0">no expiry</option>
  </select>
  <button>Create token</button>
</form>
