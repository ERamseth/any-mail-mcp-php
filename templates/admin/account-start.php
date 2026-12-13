<?php /** @var ?string $error @var string $email @var string $name @var string $language @var list<string> $languages @var bool $first @var list<array> $hints @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */
$labels = ['en' => 'English', 'de' => 'Deutsch'];
?>
<?php if ($first): ?><?= $view('partials/steps', ['current' => 2]) ?><?php endif ?>
<div class="info"><b>What you need</b>
  <ol>
    <li>The <b>e-mail address</b> you want Claude to use.</li>
    <li>Its <b>password</b> – for Gmail, iCloud, Yahoo and others a special <b>app password</b> (see below).</li>
  </ol>
  The server settings (IMAP and SMTP) are looked up automatically. You can check them in the next step.</div>
<details>
  <summary>Gmail, iCloud, Outlook, GMX …: what to do first</summary>
  <?php foreach ($hints as $h): ?>
  <p><b><?= $e($h['provider']) ?>:</b> <?= $e($h['hint']) ?>
    <?php if ($h['url']): ?><a href="<?= $e($h['url']) ?>" target="_blank" rel="noopener">Open settings</a><?php endif ?></p>
  <?php endforeach ?>
  <p><b>Your own domain / web hosting</b> (e.g. Plesk, cPanel, Infomaniak, Hostpoint): the normal mailbox password works.</p>
</details>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post" action="<?= $e($ui->url('/admin/account')) ?>">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="detect">
  <label for="email">E-mail address</label>
  <input id="email" type="email" name="email" value="<?= $e($email) ?>" autocomplete="off" placeholder="you@example.com" required>
  <label for="pw">Password of this mailbox <span class="muted">(or app password)</span></label>
  <input id="pw" type="password" name="password" autocomplete="new-password" required>
  <p class="hint">Stored encrypted on your server. It is never shown again or sent to Claude.</p>
  <label for="name">Your name, as recipients see it</label>
  <input id="name" name="name" value="<?= $e($name) ?>" placeholder="Anna Muster">
  <label for="lang">Language of texts the server writes</label>
  <select id="lang" name="language">
    <?php foreach ($languages as $l): ?><option value="<?= $e($l) ?>"<?= $l === $language ? ' selected' : '' ?>><?= $e($labels[$l] ?? $l) ?></option><?php endforeach ?>
  </select>
  <p class="hint">Used for things like "Accepted:" in calendar replies and the quote header in replies.</p>
  <div class="row"><button>Find server settings</button><a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Cancel</a></div>
</form>
<?= $view('partials/help-card', ['base' => $ui->base, 'context' => 'Not sure which password or settings to use?']) ?>
