<?php /** Advice per mail provider (app passwords etc.). @var list<array> $hints @var Closure $e */ ?>
<?php foreach ($hints as $h): ?>
<p><b><?= $e($h['provider']) ?>:</b> <?= $e($h['hint']) ?>
  <?php if ($h['url']): ?><a href="<?= $e($h['url']) ?>" target="_blank" rel="noopener">Open settings</a><?php endif ?></p>
<?php endforeach ?>
