<?php /** @var array $user @var ?string $error @var list<string> $mailboxes @var AnyMailMcp\Admin\Ui $ui @var Closure $e */ ?>
<p class="muted">Signed in as <b><?= $e($user['login']) ?></b> · <?= $user['role'] === 'admin' ? 'Admin' : 'User' ?></p>
<?php if ($user['login'] === AnyMailMcp\Users::LEGACY_ADMIN): ?>
<div class="alert warn">You sign in with the login <b>admin</b> from the time before team accounts. Please change it to your e-mail address below.</div>
<?php endif ?>
<form method="post">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="name">
  <div class="grid">
    <div><label for="name">Your name</label><input id="name" name="name" value="<?= $e($user['name']) ?>" required></div>
    <div><label for="login">Your e-mail (login)</label><input id="login" name="login" value="<?= $e($user['login']) ?>" autocomplete="username" required></div>
  </div>
  <label for="cur-login">Current password <span class="muted">(only needed when you change your e-mail)</span></label>
  <input id="cur-login" type="password" name="current" autocomplete="current-password">
  <div class="row"><button class="secondary">Save</button></div>
</form>

<h2>Your mailboxes</h2>
<?php if ($mailboxes === []): ?><p class="muted">None yet. An admin can give you access under People.</p><?php else: ?>
<table>
<?php foreach ($mailboxes as $mb): ?>
  <tr><td><?= $e($mb) ?></td><td class="muted"><?= isset($user['signatures'][$mb]) ? 'personal signature' : 'mailbox signature' ?></td>
    <td><a href="<?= $e($ui->url('/admin/signature?email=' . rawurlencode($mb))) ?>">Signature</a></td></tr>
<?php endforeach ?>
</table>
<?php endif ?>

<h2>Change password</h2>
<p class="muted">This also signs out all your connected apps; you then reconnect them with the new password.</p>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="password">
  <input type="hidden" name="username" value="<?= $e($user['login']) ?>" autocomplete="username">
  <label for="cur">Current password</label>
  <input id="cur" type="password" name="current" autocomplete="current-password" required>
  <label for="pw">New password (min. 12 characters)</label>
  <input id="pw" type="password" name="password" minlength="12" autocomplete="new-password" required>
  <label for="pw2">Repeat</label>
  <input id="pw2" type="password" name="password2" minlength="12" autocomplete="new-password" required>
  <div class="row"><button>Change password</button></div>
</form>
