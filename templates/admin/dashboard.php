<?php /** @var string $mcpUrl @var array<string, array> $accounts @var AnyMailMcp\Admin\Ui $ui @var Closure $e */ ?>
<h2>Connect</h2>
<p>Connector URL:</p>
<code class="big"><?= $e($mcpUrl) ?></code>
<details>
  <summary>How to connect</summary>
  <p><b>claude.ai, Claude Desktop and mobile:</b> Settings → Connectors → Add custom connector → paste the URL → Add.
  Click Connect and sign in with the admin password. The connector then works in all your Claude apps.</p>
  <p><b>Claude Code:</b> <code>claude mcp add --transport http any-mail <?= $e($mcpUrl) ?></code>, then <code>/mcp</code> to sign in.</p>
  <p><b>ChatGPT:</b> Settings → Apps &amp; Connectors → Advanced → enable developer mode, then Create → paste the URL, authentication OAuth.</p>
  <p><b>Other clients without OAuth:</b> create an access token under <a href="<?= $e($ui->url('/admin/connections')) ?>">Connections</a>.</p>
</details>

<h2>Mailboxes</h2>
<?php if ($accounts === []): ?>
<p class="muted">No mailbox yet.</p>
<?php else: ?>
<table>
<?php foreach ($accounts as $a): ?>
  <tr>
    <td><a href="<?= $e($ui->url('/admin/account?email=' . rawurlencode($a['email']))) ?>"><?= $e($a['email']) ?></a>
      <?php if ($a['name'] !== ''): ?><div class="muted"><?= $e($a['name']) ?></div><?php endif ?></td>
    <td class="muted"><?= $e(implode(', ', array_keys(array_filter($a['permissions']))) ?: 'read + drafts only') ?></td>
  </tr>
<?php endforeach ?>
</table>
<?php endif ?>
<div class="row"><a class="button" href="<?= $e($ui->url('/admin/account')) ?>">Add mailbox</a></div>
