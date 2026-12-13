<?php /** @var ?string $error @var Closure $e */ ?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post">
  <label for="pw">Admin password</label>
  <input id="pw" type="password" name="password" autocomplete="current-password" autofocus required>
  <div class="row"><button>Sign in</button></div>
</form>
