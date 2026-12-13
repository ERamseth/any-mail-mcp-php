<?php
/** @var array $acc @var array $sig @var ?string $error @var ?string $logoUrl @var ?string $preview trusted (admin's own HTML)
 *  @var bool $isAdmin @var bool $uses @var ?array $personal @var ?string $personalPreview
 *  @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$q = '?email=' . rawurlencode($acc['email']);
?>
<?php if ($isAdmin): ?>
<div class="mb-links tabs">
  <a href="<?= $e($ui->url('/admin/account' . $q)) ?>">Settings</a>
  <b>Signature</b>
  <a href="<?= $e($ui->url('/admin/activity?account=' . rawurlencode($acc['email']))) ?>">Activity</a>
</div>
<?php endif ?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>

<?php if ($uses): ?>
<h2>Your personal signature</h2>
<p class="muted">Used in e-mails <b>you</b> write from <?= $e($acc['email']) ?> with Claude or ChatGPT. Leave it empty to use the mailbox signature below.</p>
<?php if ($personalPreview !== null): ?><div class="sig-preview">-- <br><?= $personalPreview ?></div><?php endif ?>
<form method="post">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="personal">
  <textarea name="text" rows="4" aria-label="Personal signature text" placeholder="<?= $e($ui->user()['name']) ?>&#10;<?= $e($acc['name'] ?: 'Team') ?>"><?= $e($personal['text'] ?? '') ?></textarea>
  <?php if ($logoUrl !== null): ?>
  <label class="check"><input type="checkbox" name="with_logo" value="1"<?= $personal === null || str_contains((string) ($personal['html'] ?? ''), 'cid:logo') ? ' checked' : '' ?>> Add the mailbox logo below my text</label>
  <?php endif ?>
  <details>
    <summary>Own HTML (advanced)</summary>
    <textarea name="html" rows="6" aria-label="Personal HTML signature"><?= $e($personal['html'] ?? '') ?></textarea>
    <p class="hint">Leave empty to build it from your text. <code>cid:logo</code> shows the mailbox logo.</p>
  </details>
  <div class="row"><button>Save my signature</button></div>
</form>
<?php endif ?>

<h2>Mailbox signature</h2>
<p class="muted">Used for everyone without a personal signature<?= $isAdmin ? '' : ' – only an admin can change it' ?>.</p>
<?php if ($preview !== null): ?><div class="sig-preview">-- <br><?= $preview ?></div><?php elseif (!$isAdmin): ?><p class="muted">None.</p><?php endif ?>

<?php if ($isAdmin): ?>
<form method="post" enctype="multipart/form-data">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="mailbox">
  <label for="text">Signature text</label>
  <textarea id="text" name="text" rows="5" placeholder="Example Ltd&#10;+1 555 0100 · example.com"><?= $e($sig['text'] ?? '') ?></textarea>
  <p class="hint">Used for plain-text e-mails, and as the HTML signature if you leave the HTML field empty.</p>

  <label for="logo">Logo <span class="muted">(optional – PNG, JPEG, GIF or WebP, max 500 KB)</span></label>
  <?php if ($logoUrl !== null): ?>
  <div class="row"><img src="<?= $e($logoUrl) ?>" alt="current logo" style="max-height:40px;max-width:200px"><label class="check"><input type="checkbox" name="remove_logo" value="1"> Remove logo</label></div>
  <?php endif ?>
  <input id="logo" type="file" name="logo" accept="image/png,image/jpeg,image/gif,image/webp">
  <p class="hint">Tip: upload it at twice the display size (e.g. 300 × 80 px for 150 × 40) so it is sharp on modern screens. Personal signatures can use it too.</p>

  <details<?= $sig['html'] !== null ? ' open' : '' ?>>
    <summary>HTML signature (advanced)</summary>
    <textarea name="html" rows="8" placeholder="&lt;b&gt;Example Ltd&lt;/b&gt;&lt;br&gt;&lt;img src=&quot;cid:logo&quot; height=&quot;40&quot;&gt;"><?= $e($sig['html'] ?? '') ?></textarea>
    <p class="hint">Leave empty to build it from the text and logo. Use <code>cid:logo</code> as image source for the uploaded logo.
      You can also paste the HTML of an existing signature.</p>
    <label class="check"><input type="radio" name="images_mode" value="link"<?= $sig['images_mode'] === 'link' ? ' checked' : '' ?>> Link the logo (recommended – no paperclip icon, some mail apps ask before showing images)</label>
    <label class="check"><input type="radio" name="images_mode" value="embed"<?= $sig['images_mode'] === 'embed' ? ' checked' : '' ?>> Embed the logo in every e-mail (always visible, shows as attachment in some apps)</label>
  </details>

  <?php if ($sig['variants'] !== []): ?>
  <div class="alert warn">This mailbox rotates between <?= count($sig['variants']) ?> signature variants (set in the configuration file); they are used instead of the signature above.
    <label class="check"><input type="checkbox" name="replace_variants" value="1"> Replace them with the signature above</label></div>
  <?php endif ?>

  <div class="row"><button>Save mailbox signature</button><a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Back</a></div>
</form>
<?php endif ?>
