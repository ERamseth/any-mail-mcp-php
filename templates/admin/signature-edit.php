<?php
/** @var array $acc @var ?string $error @var ?int $index @var array{text: ?string, html: ?string} $variant @var ?string $logoUrl @var int $count
 *  @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$back = $ui->url('/admin/signature?email=' . rawurlencode($acc['email']));
$html = (string) ($variant['html'] ?? '');
$text = (string) ($variant['text'] ?? '');
?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<p class="muted">Write the signature like in a mail app. It is added below e-mails from <?= $e($acc['email']) ?>
  <?= $count > 1 || $index === null ? '– one of the variants is picked at random for each e-mail' : '' ?>.</p>

<form method="post" class="sig-edit" novalidate data-logo="<?= $e((string) $logoUrl) ?>">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="variant_save"><input type="hidden" name="index" value="<?= $index ?? 'new' ?>">

  <div class="sig-toolbar" hidden>
    <span class="sig-group">
      <button type="button" data-cmd="bold" title="Bold (⌘B)"><b>B</b></button>
      <button type="button" data-cmd="italic" title="Italic (⌘I)"><i>I</i></button>
      <button type="button" data-cmd="underline" title="Underline (⌘U)"><u>U</u></button>
      <label class="sig-color" title="Text colour"><span>A</span><input type="color" data-cmd="foreColor" value="#1a73e8" aria-label="Text colour"></label>
    </span>
    <span class="sig-group">
      <button type="button" data-cmd="link" title="Link">Link</button>
      <?php if ($logoUrl !== null): ?><button type="button" data-cmd="logo" title="Insert the mailbox logo at the cursor">Logo</button><?php endif ?>
      <button type="button" data-cmd="removeFormat" title="Remove formatting of the selection">Clear</button>
    </span>
    <span class="sig-group">
      <button type="button" data-cmd="undo" title="Undo (⌘Z)">↶</button>
      <button type="button" data-cmd="redo" title="Redo (⇧⌘Z)">↷</button>
    </span>
    <span class="sig-group sig-mode">
      <button type="button" data-mode="visual" class="on">Visual</button>
      <button type="button" data-mode="html">HTML</button>
    </span>
  </div>
  <div class="sig-linkbar" hidden>
    <input type="text" inputmode="url" placeholder="https://example.com  ·  mailto:name@example.com  ·  tel:+41…" aria-label="Link address">
    <button type="button" data-link="apply" class="small">Apply</button>
    <button type="button" data-link="remove" class="small secondary">Remove link</button>
    <button type="button" data-link="close" class="small secondary">Cancel</button>
  </div>
  <div class="sig-editor sig-preview" contenteditable="true" hidden aria-label="Signature"></div>

  <label for="html" class="sig-html-label">Signature (HTML)</label>
  <textarea id="html" name="html" class="sig-html" rows="12" spellcheck="false"><?= $e($html) ?></textarea>
  <p class="hint sig-html-hint">Paste or write HTML. <code>cid:logo</code> shows the mailbox logo.</p>

  <details<?= $text !== '' ? ' open' : '' ?>>
    <summary>Plain-text version</summary>
    <p class="hint">Some recipients read e-mails as plain text. By default it is made from the signature above, with link addresses written out.</p>
    <label class="check"><input type="radio" name="text_mode" value="auto"<?= $text === '' ? ' checked' : '' ?>> Make it automatically (recommended)</label>
    <label class="check"><input type="radio" name="text_mode" value="custom"<?= $text !== '' ? ' checked' : '' ?>> Write my own:</label>
    <textarea name="text" rows="5" aria-label="Plain-text signature"><?= $e($text) ?></textarea>
  </details>

  <div class="row">
    <button><?= $index === null ? 'Add variant' : 'Save' ?></button>
    <a class="button secondary" href="<?= $e($back) ?>">Cancel</a>
  </div>
</form>
<script src="<?= $e($ui->url('/assets/sig-editor.js')) ?>" defer></script>
