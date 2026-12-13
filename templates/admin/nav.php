<?php /** @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$u = $ui->user();
$here = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$path = fn (string $p) => (string) parse_url($ui->url($p), PHP_URL_PATH);
$section = match (true) {
    $here === $path('/admin/activity') => 'activity',
    $here === $path('/admin/stats') => 'stats',
    $here === $path('/admin/approvals') => 'approvals',
    $here === $path('/admin/connections') => 'connections',
    $here === $path('/admin/users') => 'people',
    $here === $path('/admin/profile') || $here === $path('/admin/password') => 'profile',
    default => 'overview',
};
$icon = [
    'overview' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
    'activity' => '<path d="M8 6h13M8 12h13M8 18h13"/><circle cx="3.5" cy="6" r="1"/><circle cx="3.5" cy="12" r="1"/><circle cx="3.5" cy="18" r="1"/>',
    'stats' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    'connections' => '<path d="M9 2v6M15 2v6M6 8h12v4a6 6 0 0 1-12 0zM12 18v4"/>',
    'approvals' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>',
    'people' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6"/>',
];
$pending = $ui->pendingApprovals();
$tabs = ['overview' => ['/admin', 'Overview'], 'activity' => ['/admin/activity', 'Activity'], 'stats' => ['/admin/stats', 'Statistics'],
    'connections' => ['/admin/connections', 'Connections']]
    + ($pending > 0 || $section === 'approvals' ? ['approvals' => ['/admin/approvals', 'Approvals']] : [])
    + ($ui->isAdmin() ? ['people' => ['/admin/users', 'People']] : []);
$name = (string) ($u['name'] ?? 'Profile');
$initial = mb_strtoupper(mb_substr(trim($name) !== '' ? $name : '?', 0, 1));
?>
<nav class="top<?= count($tabs) > 5 ? ' many' : '' ?>" aria-label="Main">
  <div class="tabs">
  <?php foreach ($tabs as $key => [$href, $label]): ?>
    <a href="<?= $e($ui->url($href)) ?>"<?= $key === $section ? ' class="on" aria-current="page"' : '' ?>><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icon[$key] ?></svg><?= $e($label) ?><?php if ($key === 'approvals' && $pending > 0): ?><span class="count-badge"><?= $pending ?></span><?php endif ?></a>
  <?php endforeach ?>
  </div>
  <div class="me">
    <a class="who<?= $section === 'profile' ? ' on' : '' ?>" href="<?= $e($ui->url('/admin/profile')) ?>" title="Your profile · <?= $e($u['login'] ?? '') ?>">
      <span class="avatar" aria-hidden="true"><?= $e($initial) ?></span><span class="who-name"><?= $e($name) ?></span><?php if ($ui->isAdmin()): ?><span class="role">Admin</span><?php endif ?>
    </a>
    <form method="post" action="<?= $e($ui->url('/admin/logout')) ?>" class="inline"><?= $ui->csrf() ?>
      <button class="signout" title="Sign out" aria-label="Sign out"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3M10 17l5-5-5-5M15 12H3"/></svg></button>
    </form>
  </div>
</nav>
