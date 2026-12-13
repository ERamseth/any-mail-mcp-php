<?php
/** @var list<array{0: string, 1: string, 2: string}> $checks @var bool $ready @var ?string $error @var string $token @var int $minutesLeft @var string $name @var string $login @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */
$icon = ['ok' => '✅', 'warn' => '⚠️', 'fail' => '❌'];
?>
<?= $view('partials/steps', ['current' => 1]) ?>
<p><b>Self-hosted e-mail meets AI.</b> any-mail-mcp lets <b>Claude</b> or <b>ChatGPT</b> read, search and draft e-mails in your self-hosted mailboxes – in Plesk, cPanel or on your own mail server.
Add as many mailboxes as you need – one connection in Claude covers all of them. Setup takes about 5 minutes: create your admin account, add a mailbox, connect Claude. Your team can get their own logins later.</p>
<?= $view('partials/how-it-works', ['base' => $ui->base]) ?>

<h2>Server check</h2>
<table>
<?php foreach ($checks as [$label, $status, $detail]): ?>
  <tr><td><?= $icon[$status] ?></td><td><?= $e($label) ?></td><td class="muted"><?= $e($detail) ?></td></tr>
<?php endforeach ?>
</table>

<?php if (!$ready): ?>
<div class="alert err">Please fix the items marked ❌ (your hosting provider can help), then reload this page.</div>
<?php else: ?>
<h2>Step 1: Your admin account</h2>
<div class="info">You sign in with this e-mail and password – here in the admin area, and once in Claude when you connect it.
  Use a long password that you use nowhere else (a password manager helps). Later you can invite your team: everyone gets their own login.</div>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= $e($token) ?>">
  <div class="grid">
    <div><label for="name">Your name</label><input id="name" name="name" value="<?= $e($name) ?>" autocomplete="name" required></div>
    <div><label for="login">Your e-mail <span class="muted">(your login)</span></label><input id="login" type="email" name="login" value="<?= $e($login) ?>" autocomplete="username" required></div>
  </div>
  <label for="pw">Password <span class="muted">(at least 12 characters)</span></label>
  <input id="pw" type="password" name="password" minlength="12" autocomplete="new-password" required>
  <label for="pw2">Repeat</label>
  <input id="pw2" type="password" name="password2" minlength="12" autocomplete="new-password" required>
  <div class="row"><button>Save and continue</button></div>
</form>
<p class="muted">For your safety this page locks itself in <?= $minutesLeft ?> minutes if setup is not finished.</p>
<?php endif ?>
<?= $view('partials/help-card', ['base' => $ui->base, 'context' => 'Stuck with the server check or not sure what to do?']) ?>
