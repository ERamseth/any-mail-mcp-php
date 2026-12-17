<?php /** @var array $s @var int $days @var ?string $person @var array<string, string> $names @var array<string, string> $people id => name (admins with a team)
 *  @var int $peopleTotal @var int $mailboxesTotal @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$admin = $ui->isAdmin();
$t = $s['totals'];
$n = fn (int $x) => number_format($x, 0, '.', "\u{2009}");
$day = fn (?string $d) => $d === null ? '–' : ($d === date('Y-m-d') ? 'today' : ($d === date('Y-m-d', strtotime('-1 day')) ? 'yesterday' : date('M j', (int) strtotime($d))));
$labels = AnyMailMcp\ActivityLog::LABELS;
$who = fn (string $id) => $names[$id] ?? 'Removed person';

// Daily bar chart: one series, one hue, rounded top, 2px gap, native tooltips (no JS allowed by the CSP).
$W = 720; $H = 160; $pad = 26;
$max = max(1, ...array_values(array_map(fn ($x) => $x["all"], $s["days"])));
$step = ($W - $pad) / count($s['days']);
$bw = max(1.0, $step - 2);
$bar = function (float $x, float $h, float $w) use ($H): string {
    $r = min(4.0, $w / 2, $h);
    $y = $H - 18 - $h;
    return sprintf('M%.1f %.1fv%.1fa%.1f %.1f 0 0 1 %.1f-%.1fh%.1fa%.1f %.1f 0 0 1 %.1f %.1fv%.1fz',
        $x, $H - 18, -($h - $r), $r, $r, $r, $r, $w - 2 * $r, $r, $r, $r, $r, $h - $r);
};
$share = fn (int $v, int $of) => $of > 0 ? max(2, (int) round(100 * $v / $of)) : 0;
?>
<p class="muted"><?= $admin ? 'How Claude, ChatGPT and other apps are used with your mailboxes – and by whom.' : 'How you use Claude, ChatGPT and other apps with your mailboxes.' ?>
  Only counts are kept here, never message contents.</p>

<form method="get" class="filters">
  <select name="days" aria-label="Period">
    <?php foreach ([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last 12 months'] as $v => $l): ?>
      <option value="<?= $v ?>"<?= $v === $days ? ' selected' : '' ?>><?= $l ?></option>
    <?php endforeach ?>
  </select>
  <?php if ($people !== []): ?>
  <select name="person" aria-label="Person">
    <option value="">Everyone</option>
    <?php foreach ($people as $id => $pn): ?><option value="<?= $e($id) ?>"<?= (string) $id === $person ? ' selected' : '' ?>><?= $e($pn) ?></option><?php endforeach ?>
  </select>
  <?php endif ?>
  <button class="secondary small">Show</button>
</form>

<div class="tiles">
  <div class="tile"><b><?= $n($t['actions']) ?></b><span>actions by AI</span></div>
  <?php if ($admin && $person === null): ?>
    <div class="tile"><b><?= $t['people'] ?><small> / <?= $peopleTotal ?></small></b><span>people active</span></div>
  <?php else: ?>
    <div class="tile"><b><?= $t['active_days'] ?><small> / <?= $days ?></small></b><span>days with use</span></div>
  <?php endif ?>
  <div class="tile"><b><?= $t['mailboxes'] ?><small> / <?= $mailboxesTotal ?></small></b><span>mailboxes used</span></div>
  <div class="tile"><b><?= $n($t['sent']) ?></b><span>e-mails sent</span></div>
  <div class="tile"><b><?= $n($t['writes'] - $t['sent']) ?></b><span>drafts &amp; other writing</span></div>
  <div class="tile<?= $t['failed'] > 0 ? ' warn' : '' ?>"><b><?= $n($t['failed']) ?></b><span><?= $t['failed'] > 0 ? '⚠ ' : '' ?>failed</span></div>
</div>

<?php if ($t['actions'] === 0): ?>
  <div class="info">No use in this period yet. As soon as someone works with their mail through Claude or ChatGPT, it shows up here.</div>
<?php else: ?>

<h3>Actions per day</h3>
<svg class="chart" viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Actions per day, highest <?= $max ?>">
  <line class="grid" x1="<?= $pad ?>" x2="<?= $W ?>" y1="<?= $H - 18 - ($H - 30) ?>" y2="<?= $H - 18 - ($H - 30) ?>"/>
  <line class="grid" x1="<?= $pad ?>" x2="<?= $W ?>" y1="<?= $H - 18 - ($H - 30) / 2 ?>" y2="<?= $H - 18 - ($H - 30) / 2 ?>"/>
  <text class="axis" x="<?= $pad - 6 ?>" y="<?= $H - 18 - ($H - 30) + 4 ?>" text-anchor="end"><?= $max ?></text>
  <text class="axis" x="<?= $pad - 6 ?>" y="<?= $H - 18 + 4 ?>" text-anchor="end">0</text>
  <line class="base" x1="<?= $pad ?>" x2="<?= $W ?>" y1="<?= $H - 18 ?>" y2="<?= $H - 18 ?>"/>
  <?php $i = 0; $keys = array_keys($s['days']); foreach ($s['days'] as $d => $v): $x = $pad + $i * $step + 1; $h = $v['all'] / $max * ($H - 30); ?>
    <g class="col"><title><?= $e(date('D, M j', (int) strtotime($d))) ?>: <?= $v['all'] ?> action<?= $v['all'] === 1 ? '' : 's' ?><?= $v['changes'] ? ', ' . $v['changes'] . ' of them writing or changing' : '' ?></title>
      <rect class="hit" x="<?= $x - 1 ?>" y="0" width="<?= $step ?>" height="<?= $H - 18 ?>"/>
      <?php if ($v['all'] > 0): ?><path class="bar" d="<?= $bar($x, max(2, $h), $bw) ?>"/><?php endif ?>
    </g>
    <?php if ($i === 0 || $i === count($keys) - 1 || ($days > 7 && $i === intdiv(count($keys), 2)) || $days === 7): ?>
      <text class="axis" x="<?= $x + $bw / 2 ?>" y="<?= $H - 3 ?>" text-anchor="<?= $i === 0 ? 'start' : ($i === count($keys) - 1 ? 'end' : 'middle') ?>"><?= $e(date('M j', (int) strtotime($d))) ?></text>
    <?php endif ?>
  <?php $i++; endforeach ?>
</svg>
<details class="small-details"><summary>Show as table</summary>
  <table class="log"><tr><th>Day</th><th class="num">Actions</th><th class="num">Writing or changing</th></tr>
  <?php foreach (array_reverse($s['days'], true) as $d => $v): if ($v['all'] === 0) { continue; } ?>
    <tr><td><?= $e(date('D, M j', (int) strtotime($d))) ?></td><td class="num"><?= $v['all'] ?></td><td class="num"><?= $v['changes'] ?></td></tr>
  <?php endforeach ?></table>
</details>

<?php
$table = function (string $title, string $first, array $rows, callable $label) use ($e, $n, $day, $share, $t): void { ?>
<h3><?= $e($title) ?></h3>
<table class="stats">
  <tr><th><?= $e($first) ?></th><th class="num">Actions</th><th class="num">Read</th><th class="num">Sent</th><th class="num">Drafts etc.</th><th class="num">Changes</th><?php if ($t['failed'] > 0): ?><th class="num">Failed</th><?php endif ?><th>Last</th></tr>
  <?php foreach ($rows as $k => $r): ?>
  <tr>
    <td><?= $label((string) $k) ?><div class="meter"><i style="width:<?= $share($r['actions'], $t['actions']) ?>%"></i></div></td>
    <td class="num"><b><?= $n($r['actions']) ?></b></td>
    <td class="num"><?= $n($r['reads']) ?></td>
    <td class="num"><?= $n($r['sent']) ?></td>
    <td class="num"><?= $n($r['writes'] - $r['sent']) ?></td>
    <td class="num"><?= $n($r['changes']) ?></td>
    <?php if ($t['failed'] > 0): ?><td class="num"><?= $r['failed'] ? '<span class="err-text">⚠ ' . $n($r['failed']) . '</span>' : '<span class="muted">0</span>' ?></td><?php endif ?>
    <td class="nowrap muted"><?= $e($day($r['last'])) ?></td>
  </tr>
  <?php endforeach ?>
</table>
<?php };

if ($admin && $person === null) {
    $table('Who uses it', 'Person', $s['people'], fn ($id) => $e($who($id)));
    $idle = array_diff_key($people ?: [$ui->userId() => ''], $s['people']);
    if ($idle !== []) {
        echo '<p class="muted">Not used in this period: ' . $e(implode(', ', array_map($who, array_keys($idle)))) . '</p>';
    }
}
$table('Which apps', 'App', $s['apps'], fn ($a) => $e($a));
$table('Which mailboxes', 'Mailbox', $s['mailboxes'], fn ($m) => '<a href="' . $e($ui->url('/admin/activity?account=' . rawurlencode($m))) . '">' . $e($m) . '</a>');
?>
<h3>What the AI does</h3>
<table class="stats narrow">
  <?php $top = max($s['tools'] ?: [1]); foreach ($s['tools'] as $tool => $c): ?>
  <tr><td><?= $e($labels[$tool] ?? $tool) ?><div class="meter"><i style="width:<?= $share($c, $top) ?>%"></i></div></td><td class="num"><b><?= $n($c) ?></b></td></tr>
  <?php endforeach ?>
</table>
<p class="muted">Details of each action: <a href="<?= $e($ui->url('/admin/activity')) ?>">Activity</a>.</p>
<?php endif ?>
