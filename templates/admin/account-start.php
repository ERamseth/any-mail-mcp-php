<?php /** @var ?string $error @var string $email @var string $name @var string $language @var list<string> $languages @var bool $first @var list<array> $hints @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */
$labels = ['en' => 'English', 'de' => 'Deutsch'];
?>
<?php if ($first): ?><?= $view('partials/steps', ['current' => 2]) ?><?php endif ?>
<div class="info"><b>What you need</b>
  <ol>
    <li>The <b>e-mail address</b> you want Claude to use.</li>
    <li>Its normal <b>mailbox password</b>.</li>
  </ol>
  The server settings (IMAP and SMTP) are looked up automatically. You can check them in the next step.<br>
  <b>More mailboxes?</b> Add them one after the other – each gets its own permissions and signature.</div>
<details open>
  <summary>Mail on your own domain (Plesk, cPanel, DirectAdmin, own server …)</summary>
  <?= $view('partials/hosting-tips') ?>
</details>
<details>
  <summary>Gmail, iCloud, Outlook, GMX …</summary>
  <p class="muted">These work too, but Claude and ChatGPT already have their own connectors for some of them. If you use one here, do this first:</p>
  <?php foreach ($hints as $h): ?>
  <p><b><?= $e($h['provider']) ?>:</b> <?= $e($h['hint']) ?>
    <?php if ($h['url']): ?><a href="<?= $e($h['url']) ?>" target="_blank" rel="noopener">Open settings</a><?php endif ?></p>
  <?php endforeach ?>
</details>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<form method="post" action="<?= $e($ui->url('/admin/account')) ?>">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="detect">
  <label for="email">E-mail address</label>
  <input id="email" type="email" name="email" value="<?= $e($email) ?>" autocomplete="off" placeholder="you@example.com" required>
  <label for="pw">Password of this mailbox <span class="muted"></span></label>
  <input id="pw" type="password" name="password" autocomplete="new-password" required>
  <p class="hint">Stored encrypted on your server. It is never shown again or sent to Claude.</p>
  <label for="name">Your name, as recipients see it</label>
  <input id="name" name="name" value="<?= $e($name) ?>" placeholder="Alex Smith">
  <label for="lang">Language of texts the server writes</label>
  <select id="lang" name="language">
    <?php foreach ($languages as $l): ?><option value="<?= $e($l) ?>"<?= $l === $language ? ' selected' : '' ?>><?= $e($labels[$l] ?? $l) ?></option><?php endforeach ?>
  </select>
  <p class="hint">Used for things like "Accepted:" in calendar replies and the quote header in replies.</p>
  <div class="row"><button>Find server settings</button><a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Cancel</a></div>
</form>
<?= $view('partials/help-card', ['base' => $ui->base, 'context' => 'Not sure which password or settings to use?']) ?>
