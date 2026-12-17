<?php /** @var list<array> $entries @var list<string> $accounts @var ?string $account @var bool $changes
 *  @var array<string, string> $people id => name (admins only) @var ?string $person @var array<string, string> $names @var bool $showNames @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view */ ?>
<p class="muted"><?= $ui->isAdmin() ? 'Everything Claude, ChatGPT and other connected apps did in the mailboxes' : 'Everything your connected apps did' ?> – last 90 days. Message texts are never stored here.</p>
<form method="get" class="filters">
  <select name="account" aria-label="Mailbox">
    <option value="">All mailboxes</option>
    <?php foreach ($accounts as $a): ?><option value="<?= $e($a) ?>"<?= $a === $account ? ' selected' : '' ?>><?= $e($a) ?></option><?php endforeach ?>
  </select>
  <?= $view('partials/person-select', ['people' => $people, 'person' => $person]) ?>
  <label class="check"><input type="checkbox" name="changes" value="1"<?= $changes ? ' checked' : '' ?>> Only changes (sent, drafts, moved, deleted …)</label>
  <button class="secondary">Show</button>
</form>
<?= $view('partials/activity-table', ['entries' => $entries, 'showAccount' => $account === null, 'names' => $showNames ? $names : []]) ?>
