<?php /** Signed-in person, shown above the card (top right). @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$u = $ui->user();
$here = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$section = $here === (string) parse_url($ui->url('/admin/profile'), PHP_URL_PATH) ? 'profile' : '';
$name = (string) ($u['name'] ?? 'Profile');
$initial = mb_strtoupper(mb_substr(trim($name) !== '' ? $name : '?', 0, 1));
?>
  <div class="me">
    <a class="who<?= $section === 'profile' ? ' on' : '' ?>" href="<?= $e($ui->url('/admin/profile')) ?>" title="Your profile · <?= $e($u['login'] ?? '') ?>">
      <span class="avatar" aria-hidden="true"><?= $e($initial) ?></span><span class="who-name"><?= $e($name) ?></span><?php if ($ui->isAdmin()): ?><span class="role">Admin</span><?php endif ?>
    </a>
    <form method="post" action="<?= $e($ui->url('/admin/logout')) ?>" class="inline"><?= $ui->csrf() ?>
      <button class="signout" title="Sign out" aria-label="Sign out"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3M10 17l5-5-5-5M15 12H3"/></svg></button>
    </form>
  </div>
