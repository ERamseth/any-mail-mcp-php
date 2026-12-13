<?php
/**
 * @var array $acc normalized account @var bool $isNew @var list<array{0: string, 1: string}> $notice
 * @var list<string> $languages @var string $action @var bool $sameSmtpPassword @var AnyMailMcp\Admin\Ui $ui @var Closure $e
 */
$labels = ['en' => 'English', 'de' => 'Deutsch'];
$encryptions = ['ssl' => 'SSL/TLS', 'starttls' => 'STARTTLS', 'none' => 'none (insecure)'];
$permissions = [
    'send' => 'Send mail (otherwise only drafts that you send yourself)',
    'move' => 'Move mail between folders',
    'delete' => 'Delete mail (to the trash; permanent delete only from the trash)',
    'folders' => 'Create, rename and delete folders',
];
?>
<?php foreach ($notice as [$kind, $msg]): ?><div class="alert <?= $e($kind) ?>"><?= $e($msg) ?></div><?php endforeach ?>
<form method="post" action="<?= $e($action) ?>">
  <?= $ui->csrf() ?>
  <div class="grid">
    <div><label for="name">Name shown to recipients</label><input id="name" name="name" value="<?= $e($acc['name']) ?>"></div>
    <div><label for="lang">Language</label><select id="lang" name="language">
      <?php foreach ($languages as $l): ?><option value="<?= $e($l) ?>"<?= $l === $acc['language'] ? ' selected' : '' ?>><?= $e($labels[$l] ?? $l) ?></option><?php endforeach ?>
    </select></div>
  </div>

  <?php foreach (['imap' => 'Incoming mail (IMAP)', 'smtp' => 'Outgoing mail (SMTP)'] as $k => $legend): $s = $acc[$k]; ?>
  <fieldset>
    <legend><?= $e($legend) ?></legend>
    <div class="grid">
      <div><label>Server</label><input name="<?= $k ?>[host]" value="<?= $e($s['host']) ?>" required></div>
      <div><label>Port</label><input name="<?= $k ?>[port]" type="number" min="1" max="65535" value="<?= (int) $s['port'] ?>" required></div>
      <div><label>Encryption</label><select name="<?= $k ?>[encryption]">
        <?php foreach ($encryptions as $v => $l): ?><option value="<?= $v ?>"<?= $v === $s['encryption'] ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach ?>
      </select></div>
      <div><label>Username</label><input name="<?= $k ?>[username]" value="<?= $e($s['username']) ?>"></div>
    </div>
    <?php if ($k === 'smtp'): ?>
    <label class="check"><input type="checkbox" name="smtp[same_password]" value="1"<?= $sameSmtpPassword ? ' checked' : '' ?>> Same password as IMAP</label>
    <?php endif ?>
    <label>Password <span class="muted">(<?= $s['password'] !== '' ? 'saved; leave empty to keep it' : 'required' ?>)</span></label>
    <input type="password" name="<?= $k ?>[password]" autocomplete="new-password">
    <label class="check"><input type="checkbox" name="<?= $k ?>[skip_cert]" value="1"<?= $s['validate_cert'] ? '' : ' checked' ?>> Skip certificate check (only for servers with self-signed certificates)</label>
  </fieldset>
  <?php endforeach ?>

  <fieldset>
    <legend>What the AI may do</legend>
    <p class="muted">Reading, searching, flags and drafts are always allowed.</p>
    <?php foreach ($permissions as $p => $label): ?>
    <label class="check"><input type="checkbox" name="permissions[<?= $p ?>]" value="1"<?= $acc['permissions'][$p] ? ' checked' : '' ?>> <?= $e($label) ?></label>
    <?php endforeach ?>
  </fieldset>

  <label class="check"><input type="checkbox" name="save_anyway" value="1"> Save anyway if the connection test fails</label>
  <div class="row">
    <button name="action" value="save">Test and save</button>
    <?php if (!$isNew): ?><button class="secondary" name="action" value="test" formnovalidate>Test saved settings</button><?php endif ?>
    <a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Back</a>
  </div>
</form>

<?php if (!$isNew): ?>
<form method="post" action="<?= $e($action) ?>" class="danger">
  <?= $ui->csrf() ?>
  <button class="danger" name="action" value="remove">Remove this mailbox</button>
  <span class="muted">Only removes it from any-mail-mcp; no mail is deleted.</span>
</form>
<?php endif ?>
