<?php /** @var string $mcpUrl @var array<string, array> $accounts @var list<string> $mine @var array<string, array> $personal @var array<string, list<string>> $usedBy
 *  @var int $people @var array<string, array> $status @var array<string, int> $lastUse @var bool $connected @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */
$admin = $ui->isAdmin();
$ago = function (?int $t): string {
    if ($t === null) { return 'never'; }
    $d = time() - $t;
    return match (true) { $d < 90 => 'just now', $d < 3600 => round($d / 60) . ' min ago', $d < 86400 => round($d / 3600) . ' h ago', default => date('M j', $t) };
};
$perm = fn (array $a) => implode(', ', array_keys(array_filter($a['permissions']))) ?: 'read + drafts only';
$q = fn (string $email) => rawurlencode($email);
?>
<?php if (($waiting = $ui->pendingApprovals()) > 0): ?>
  <div class="alert warn"><b><?= $waiting ?> request<?= $waiting === 1 ? '' : 's' ?> waiting for approval</b> – e.g. an e-mail to a new recipient.
    <a href="<?= $e($ui->url('/admin/approvals')) ?>">Review now</a></div>
<?php endif ?>
<?php if (!empty($otherAddress)): ?>
  <form method="post" class="alert warn"><?= $ui->csrf() ?>This site is set up for <b><?= $e($ui->base) ?></b>, but you opened it as <b><?= $e($otherAddress) ?></b>.
    If the address changed for good: <button class="small" name="action" value="use_address">Use <?= $e($otherAddress) ?></button></form>
<?php endif ?>
<?php if (!empty($dataInWebRoot)): ?>
  <div class="alert warn">Your data folder is inside the website folder. It is protected, but safer outside: the app moves it there by itself as soon as it may
    create the folder <code><?= $e(basename($ui->cfg->appDir)) ?>-data</code> next to the app folder. Your hosting does not allow that yet – ask your host,
    or create that folder yourself and move the contents of <code>data/</code> into it.</div>
<?php endif ?>
<?php if (($ui->user()['login'] ?? '') === AnyMailMcp\Users::LEGACY_ADMIN): ?>
  <div class="alert warn">New: team accounts. You now sign in with the login <b>admin</b> – please <a href="<?= $e($ui->url('/admin/profile')) ?>">set your e-mail address as login</a>.</div>
<?php endif ?>
<?php if ($accounts === [] && $admin): ?>
  <?= $view('partials/steps', ['current' => 2]) ?>
  <div class="info">Next: add the mailbox Claude should work with. You can add as many as you like – e.g. <code>info@</code>, <code>support@</code> and your personal address.</div>
  <div class="row"><a class="button" href="<?= $e($ui->url('/admin/account')) ?>">Add mailbox</a></div>
<?php elseif ($mine === [] && !$admin): ?>
  <div class="info">You don't have access to a mailbox yet. Ask your administrator to give you one – then connect Claude or ChatGPT here.</div>
<?php elseif (!$connected && $mine !== []): ?>
  <?php if ($admin): ?><?= $view('partials/steps', ['current' => 3]) ?><?php endif ?>
  <h2><?= $admin ? 'Last step: connect' : 'Connect' ?> Claude or ChatGPT</h2>
  <p>Your connector URL – this is all Claude or ChatGPT needs. When it asks you to sign in, use <b>your</b> e-mail and password.
    One connection gives access to all your mailboxes below.</p>
  <code class="big"><?= $e($mcpUrl) ?></code>
  <?= $view('partials/connect-steps', ['base' => $ui->base, 'mcpUrl' => $mcpUrl]) ?>
<?php endif ?>

<?php if ($accounts !== []): ?>
<div class="section-head">
  <h2><?= $admin ? 'Mailboxes' : 'Your mailboxes' ?> <span class="count"><?= count($accounts) ?></span></h2>
  <form method="post" class="inline"><?= $ui->csrf() ?><button class="secondary small" name="action" value="check">Check all now</button></form>
</div>
<p class="muted"><?= $admin
    ? 'Choose per mailbox who may use it. Claude shows each person only their mailboxes and picks the right one ("check support@ for open questions").'
    : 'Claude sees these mailboxes and picks the right one ("check support@ for open questions").' ?></p>
<div class="mailboxes">
<?php foreach ($accounts as $email => $a): $s = $status[$email] ?? null; $uses = in_array($email, $mine, true); ?>
  <div class="mailbox">
    <div class="mb-head">
      <span class="dot <?= $s === null ? 'unknown' : ($s['ok'] ? 'ok' : 'bad') ?>" title="<?= $s === null ? 'not checked yet' : ($s['ok'] ? 'connection works' : 'connection failed') ?>"></span>
      <a class="mb-email" href="<?= $e($ui->url(($admin ? '/admin/account?email=' : '/admin/signature?email=') . $q($email))) ?>"><?= $e($email) ?></a>
      <?php if ($s !== null && $s['ok'] && $s['unseen'] !== null): ?><span class="badge"><?= (int) $s['unseen'] ?> unread</span><?php endif ?>
    </div>
    <?php if ($a['name'] !== ''): ?><div class="muted"><?= $e($a['name']) ?></div><?php endif ?>
    <?php if ($s !== null && !$s['ok']): ?><div class="err-text"><?= $e($s['error'] ?? 'Connection failed') ?></div><?php endif ?>
    <div class="mb-meta muted">
      <?php if ($admin): ?>Used by: <?= $e(implode(', ', $usedBy[$email] ?? []) ?: 'nobody yet') ?><br><?php endif ?>
      May: <?= $e($perm($a)) ?><br>
      Last used by AI: <?= $e($ago($lastUse[$email] ?? null)) ?><br>
      Signature: <?= $uses && isset($personal[$email]) ? 'your personal one' : ($a['signature']['text'] !== null || $a['signature']['html'] !== null || $a['signature']['variants'] !== [] ? 'mailbox signature' : 'none') ?>
    </div>
    <div class="mb-links">
      <?php if ($admin): ?><a href="<?= $e($ui->url('/admin/account?email=' . $q($email))) ?>">Settings</a><?php endif ?>
      <a href="<?= $e($ui->url('/admin/signature?email=' . $q($email))) ?>">Signature</a>
      <a href="<?= $e($ui->url('/admin/activity?account=' . $q($email))) ?>">Activity</a>
    </div>
  </div>
<?php endforeach ?>
  <?php if ($admin): ?><a class="mailbox add" href="<?= $e($ui->url('/admin/account')) ?>"><span>+</span>Add another mailbox</a><?php endif ?>
</div>

<?php if ($admin && $people === 1): ?>
<div class="info"><b>Working in a team?</b> Invite colleagues under <a href="<?= $e($ui->url('/admin/users')) ?>">People</a>.
  Everyone gets their own login and connects their own Claude or ChatGPT – you decide who may use which mailbox.</div>
<?php endif ?>

<?php if ($connected): ?>
<h2>Connector URL</h2>
<p class="muted">The same URL for everyone; each person signs in with their own login.</p>
<code class="big"><?= $e($mcpUrl) ?></code>
<details><summary>How to connect another app or device</summary><?= $view('partials/connect-steps', ['base' => $ui->base, 'mcpUrl' => $mcpUrl]) ?></details>
<?php endif ?>
<?php endif ?>
<?= $view('partials/help-card', ['base' => $ui->base, 'context' => 'Questions about connecting Claude or about what it can do with your mail?']) ?>
