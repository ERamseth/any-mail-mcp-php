<?php /** @var AnyMailMcp\Admin\Ui $ui @var list<array{0: string, 1: string}> $flash @var Closure $e */ ?>
<nav>
  <a href="<?= $e($ui->url('/admin')) ?>">Overview</a>
  <a href="<?= $e($ui->url('/admin/activity')) ?>">Activity</a>
  <a href="<?= $e($ui->url('/admin/connections')) ?>">Connections</a>
  <a href="<?= $e($ui->url('/admin/password')) ?>">Password</a>
  <form method="post" action="<?= $e($ui->url('/admin/logout')) ?>" class="inline"><?= $ui->csrf() ?><button class="link">Sign out</button></form>
</nav>
<?php foreach ($flash as [$kind, $msg]): ?>
<div class="alert <?= $e($kind) ?>"><?= $e($msg) ?></div>
<?php endforeach ?>
