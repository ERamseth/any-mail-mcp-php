<?php /** @var string $text @var AnyMailMcp\Admin\Ui $ui @var Closure $e */ ?>
<p><?= $e($text) ?></p>
<p><a href="<?= $e($ui->url('/admin')) ?>">Back to the overview</a></p>
