<?php /** @var int $current 1..3 (4 = all done) @var Closure $e */
$steps = [1 => 'Admin password', 2 => 'Add mailbox', 3 => 'Connect AI app'];
?>
<ol class="steps">
<?php foreach ($steps as $n => $label): ?>
  <li class="<?= $n < $current ? 'done' : ($n === $current ? 'current' : '') ?>"><span><?= $n < $current ? '✓' : $n ?></span><?= $e($label) ?></li>
<?php endforeach ?>
</ol>
