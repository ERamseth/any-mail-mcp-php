<?php /** @var array $user @var ?string $error @var list<string> $mailboxes @var Closure $e */ ?>
<p>Hi <b><?= $e($user['name']) ?></b>! You can use these mailboxes with Claude or ChatGPT:</p>
<ul><?php foreach ($mailboxes as $mb): ?><li><?= $e($mb) ?></li><?php endforeach ?><?php if ($mailboxes === []): ?><li class="muted">none yet – your administrator can add some later</li><?php endif ?></ul>
<p>Choose your password. You sign in with <b><?= $e($user['login']) ?></b>.</p>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post">
  <input type="hidden" name="username" value="<?= $e($user['login']) ?>" autocomplete="username">
  <label for="pw">Password <span class="muted">(at least 12 characters)</span></label>
  <input id="pw" type="password" name="password" minlength="12" autocomplete="new-password" required>
  <label for="pw2">Repeat</label>
  <input id="pw2" type="password" name="password2" minlength="12" autocomplete="new-password" required>
  <div class="row"><button>Save and continue</button></div>
</form>
