<?php /** @var list<array{0: string, 1: string}> $flash @var Closure $e */ foreach ($flash as [$kind, $msg]): ?>
<div class="alert <?= $e($kind) ?>"><?= $e($msg) ?></div>
<?php endforeach ?>
