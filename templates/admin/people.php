<?php
/** @var array<string, array> $users @var string $me @var list<string> $mailboxes @var ?array{name: string, url: string} $invite @var ?string $error
 *  @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$boxes = function (string $prefix, array $selected) use ($mailboxes, $e): string {
    if ($mailboxes === []) {
        return '<p class="muted">No mailboxes yet.</p>';
    }
    $out = '';
    foreach ($mailboxes as $mb) {
        $out .= '<label class="check"><input type="checkbox" name="mailboxes[' . $e($mb) . ']" value="1"' . (in_array($mb, $selected, true) ? ' checked' : '') . '> ' . $e($mb) . '</label>';
    }
    return $out;
};
$roleSelect = fn (string $role) => '<select name="role"><option value="user"' . ($role === 'user' ? ' selected' : '') . '>User – uses the mailboxes below</option>'
    . '<option value="admin"' . ($role === 'admin' ? ' selected' : '') . '>Admin – also manages mailboxes and people</option></select>';
?>
<p class="muted">Everyone in your team signs in with their own e-mail and password and connects their own Claude or ChatGPT.
They only see the mailboxes you tick here – and they never see mailbox passwords.</p>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<?php if ($invite): ?>
<div class="alert ok"><b>Invitation link for <?= $e($invite['name']) ?></b> – copy it and send it to them (chat, e-mail …). It works once, for 7 days:</div>
<code class="big"><?= $e($invite['url']) ?></code>
<p class="muted">They open it, choose a password and can connect Claude or ChatGPT right away.</p>
<?php endif ?>

<?php foreach ($users as $id => $u): $id = (string) $id; ?>
<details class="client"<?= count($users) === 1 ? ' open' : '' ?>>
  <summary><?= $e($u['name']) ?> <span class="muted">– <?= $e($u['login']) ?> · <?= $u['role'] === 'admin' ? 'Admin' : 'User' ?>
    · <?= count($u['mailboxes']) ?> mailbox<?= count($u['mailboxes']) === 1 ? '' : 'es' ?><?= $u['password_hash'] === null ? ' · invitation open' : '' ?><?= $id === $me ? ' · you' : '' ?></span></summary>
  <form method="post">
    <?= $ui->csrf() ?><input type="hidden" name="id" value="<?= $e($id) ?>">
    <label>Role</label><?= $roleSelect($u['role']) ?>
    <label>Mailboxes <?= $e($u['name']) ?> can use in Claude / ChatGPT</label>
    <?= $boxes('m', $u['mailboxes']) ?>
    <div class="row">
      <button name="action" value="update">Save</button>
      <button class="secondary" name="action" value="invite"><?= $u['password_hash'] === null ? 'New invitation link' : 'Password reset link' ?></button>
      <?php if ($id !== $me): ?><button class="danger" name="action" value="remove" formnovalidate>Remove</button><?php endif ?>
    </div>
  </form>
</details>
<?php endforeach ?>

<h2>Add a person</h2>
<form method="post">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="create">
  <div class="grid">
    <div><label for="pname">Name</label><input id="pname" name="name" placeholder="Alex Smith" required></div>
    <div><label for="plogin">E-mail (their login)</label><input id="plogin" name="login" type="email" placeholder="alex@your-domain.com" required></div>
  </div>
  <label>Role</label><?= $roleSelect('user') ?>
  <label>Mailboxes they can use</label>
  <?= $boxes('n', []) ?>
  <div class="row"><button>Add and create invitation link</button></div>
</form>
<p class="muted">No e-mail is sent: you get a link to pass on. Removing a person signs them out of all their apps immediately.</p>
