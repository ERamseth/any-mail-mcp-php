<?php
/** @var array $acc @var array $sig @var ?string $error @var ?string $logoUrl @var list<array{text: ?string, html: ?string, preview: ?string}> $variants
 *  @var bool $undo
 *  @var bool $isAdmin @var bool $uses @var ?array $personal @var ?string $personalPreview
 *  @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */
$q = '?email=' . rawurlencode($acc['email']);
?>
<?php if ($isAdmin): ?>
<?= $view('partials/mailbox-tabs', ['ui' => $ui, 'email' => $acc['email'], 'current' => 'signature']) ?>
<?php endif ?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<?php if ($acc['plain_text'] ?? false): ?><div class="info">Extra plain text protection is on for this mailbox: e-mails that Claude writes get the text version of the signature, without formatting and pictures.</div><?php endif ?>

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
<p class="muted">Used for everyone without a personal signature<?= $isAdmin ? '' : ' – only an admin can change it' ?>.
  <?php if (count($variants) > 1): ?><b><?= count($variants) ?> variants</b> – one is picked at random for each e-mail.<?php endif ?></p>

<?php if ($undo && $isAdmin): ?>
<form method="post" class="alert ok undo-bar"><?= $ui->csrf() ?><input type="hidden" name="action" value="variant_undo">
  <span>Deleted.</span> <button class="secondary small">Undo</button></form>
<?php endif ?>

<?php if ($variants === []): ?>
  <div class="info">No signature yet<?= $isAdmin ? '' : '.' ?><?php if ($isAdmin): ?> – <a href="<?= $e($ui->url('/admin/signature' . $q . '&edit=new')) ?>">create one</a>.<?php endif ?></div>
<?php endif ?>

<?php foreach ($variants as $i => $v): ?>
<div class="variant">
  <div class="variant-head">
    <span class="muted"><?= count($variants) > 1 ? 'Variant ' . ($i + 1) : 'Signature' ?><?= $v['text'] !== null ? ' · own plain-text version' : '' ?></span>
    <span class="variant-actions">
      <button type="button" class="secondary small sig-copy" hidden title="Copy this signature to paste it into Apple Mail, Outlook or Gmail">Copy</button>
    <?php if ($isAdmin): ?>
      <a class="button secondary small" href="<?= $e($ui->url('/admin/signature' . $q . '&edit=' . $i)) ?>">Edit</a>
      <a class="button secondary small" href="<?= $e($ui->url('/admin/signature' . $q . '&edit=new&copy=' . $i)) ?>" title="New variant based on this one">Duplicate</a>
      <form method="post"><?= $ui->csrf() ?><input type="hidden" name="action" value="variant_delete"><input type="hidden" name="index" value="<?= $i ?>">
        <button class="secondary small danger-text">Delete</button></form>
    <?php endif ?>
    </span>
  </div>
  <div class="sig-preview">-- <br><div class="sig-body"><?= $v['preview'] ?></div></div>
</div>
<?php endforeach ?>

<?php if ($variants !== []): ?>
<p class="hint">Use the same signature in your mail app: <b>Copy</b>, then paste it in Apple Mail (Settings → Signatures), Outlook or Gmail. The logo stays on this server.</p>
<script src="<?= $e($ui->url('/assets/sig-copy.js')) ?>" defer></script>
<?php endif ?>
<?php if ($isAdmin): ?>
<?php if ($variants !== []): ?>
<p><a class="button secondary" href="<?= $e($ui->url('/admin/signature' . $q . '&edit=new')) ?>">+ Add variant</a>
  <span class="hint">Several variants rotate – e.g. a different project or offer in each e-mail.</span></p>
<?php endif ?>

<h2>Logo</h2>
<form method="post" enctype="multipart/form-data">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="settings">
  <?php if ($logoUrl !== null): ?>
  <div class="row" style="margin-top:0;align-items:center"><img src="<?= $e($logoUrl) ?>" alt="current logo" style="max-height:40px;max-width:200px"><label class="check" style="margin:0"><input type="checkbox" name="remove_logo" value="1"> Remove logo (also from the signatures)</label></div>
  <label for="logo">Replace logo</label>
  <?php else: ?>
  <label for="logo">Logo <span class="muted">(optional – PNG, JPEG, GIF or WebP, max 500 KB)</span></label>
  <?php endif ?>
  <input id="logo" type="file" name="logo" accept="image/png,image/jpeg,image/gif,image/webp">
  <p class="hint">Upload it at twice the display size (e.g. 300 × 80 px for 150 × 40) so it is sharp. In the editor, the <b>Logo</b> button inserts it.</p>
  <label class="check"><input type="radio" name="images_mode" value="link"<?= $sig['images_mode'] === 'link' ? ' checked' : '' ?>> Link the logo (no paperclip icon; some mail apps ask before showing images)</label>
  <label class="check"><input type="radio" name="images_mode" value="embed"<?= $sig['images_mode'] === 'embed' ? ' checked' : '' ?>> Embed the logo in every e-mail (the default – always visible, shows as attachment in some apps)</label>
  <div class="row"><button>Save logo settings</button><a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Back</a></div>
</form>
<?php endif ?>
