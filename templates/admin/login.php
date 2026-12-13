<?php /** @var ?string $error @var string $login @var Closure $e */ ?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post">
  <label for="login">E-mail</label>
  <input id="login" name="login" value="<?= $e($login) ?>" autocomplete="username" autocapitalize="none" autofocus required>
  <label for="pw">Password</label>
  <input id="pw" type="password" name="password" autocomplete="current-password" required>
  <div class="row"><button>Sign in</button></div>
</form>
<p class="muted">No account yet or forgot your password? Ask your administrator for an invitation link.</p>
