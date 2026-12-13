<?php /** @var ?string $error @var string $email @var string $name @var string $language @var list<string> $languages @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$labels = ['en' => 'English', 'de' => 'Deutsch'];
?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post" action="<?= $e($ui->url('/admin/account')) ?>">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="detect">
  <label for="email">E-mail address</label>
  <input id="email" type="email" name="email" value="<?= $e($email) ?>" autocomplete="off" required>
  <label for="pw">Password of this mailbox</label>
  <input id="pw" type="password" name="password" autocomplete="new-password" required>
  <p class="muted">Gmail, iCloud, Yahoo and others need an <b>app password</b> here, not your normal password. It is stored encrypted.</p>
  <label for="name">Your name as shown to recipients</label>
  <input id="name" name="name" value="<?= $e($name) ?>">
  <label for="lang">Language for texts the server writes (e.g. "Accepted:")</label>
  <select id="lang" name="language">
    <?php foreach ($languages as $l): ?><option value="<?= $e($l) ?>"<?= $l === $language ? ' selected' : '' ?>><?= $e($labels[$l] ?? $l) ?></option><?php endforeach ?>
  </select>
  <div class="row"><button>Find server settings</button><a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Cancel</a></div>
</form>
