<?php
/** @var list<array{0: string, 1: string, 2: string}> $checks @var bool $ready @var ?string $error @var string $token @var int $minutesLeft @var Closure $e */
$icon = ['ok' => '✅', 'warn' => '⚠️', 'fail' => '❌'];
?>
<p>Welcome! Setup takes two steps: choose an admin password, then add a mailbox.</p>

<h2>1. Server check</h2>
<table>
<?php foreach ($checks as [$label, $status, $detail]): ?>
  <tr><td><?= $icon[$status] ?></td><td><?= $e($label) ?></td><td class="muted"><?= $e($detail) ?></td></tr>
<?php endforeach ?>
</table>

<?php if (!$ready): ?>
<div class="alert err">Please fix the items marked ❌ (ask your hosting provider if needed), then reload this page.</div>
<?php else: ?>
<h2>2. Admin password</h2>
<p class="muted">You type it when you connect Claude or ChatGPT and when you open this admin area.
Use a long, unique password (a password manager helps).</p>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= $e($token) ?>">
  <label for="pw">Admin password</label>
  <input id="pw" type="password" name="password" minlength="12" autocomplete="new-password" required>
  <label for="pw2">Repeat</label>
  <input id="pw2" type="password" name="password2" minlength="12" autocomplete="new-password" required>
  <div class="row"><button>Save and continue</button></div>
</form>
<p class="muted">For your safety this page locks itself in <?= $minutesLeft ?> minutes if setup is not finished.</p>
<?php endif ?>
