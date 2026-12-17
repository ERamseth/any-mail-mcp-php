<?php /** Links between the pages of one mailbox (admins). @var string $email @var string $current settings|signature @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$q = rawurlencode($email);
$tabs = ['settings' => ['Settings', '/admin/account?email='], 'signature' => ['Signature', '/admin/signature?email='], 'activity' => ['Activity', '/admin/activity?account=']];
?>
<div class="mb-links tabs">
  <?php foreach ($tabs as $key => [$label, $path]): ?>
  <?php if ($key === $current): ?><b><?= $label ?></b><?php else: ?><a href="<?= $e($ui->url($path . $q)) ?>"><?= $label ?></a><?php endif ?>

  <?php endforeach ?>
</div>
