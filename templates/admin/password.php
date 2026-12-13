<?php /** @var ?string $error @var AnyMailMcp\Admin\Ui $ui @var Closure $e */ ?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post">
  <?= $ui->csrf() ?>
  <label for="cur">Current password</label>
  <input id="cur" type="password" name="current" autocomplete="current-password" required>
  <label for="pw">New password (min. 12 characters)</label>
  <input id="pw" type="password" name="password" minlength="12" autocomplete="new-password" required>
  <label for="pw2">Repeat</label>
  <input id="pw2" type="password" name="password2" minlength="12" autocomplete="new-password" required>
  <div class="row"><button>Change password</button></div>
</form>
