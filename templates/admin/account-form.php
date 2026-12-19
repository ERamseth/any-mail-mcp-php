<?php
/**
 * @var array $acc normalized account @var bool $isNew @var list<array{0: string, 1: string}> $notice
 * @var array<string, string> $people id => label @var list<string> $access @var list<array> $activity @var array<string, string> $languages code => name @var string $action @var bool $sameSmtpPassword @var list<array> $hints @var bool $failed
 * @var AnyMailMcp\Admin\Ui $ui @var Closure $e @var Closure $view
 */
$encryptions = ['ssl' => 'SSL/TLS', 'starttls' => 'STARTTLS', 'none' => 'none (insecure)'];
$permissions = [
    'send' => ['Send e-mails', 'Without it Claude only writes drafts, which you send yourself from your mail app. Recommended: off at first.'],
    'move' => ['Move e-mails between folders', 'For sorting and archiving.'],
    'delete' => ['Delete e-mails', 'Moves them to the trash; permanent deletion only from the trash.'],
    'folders' => ['Manage folders', 'Create, rename and delete folders.'],
];
?>
<?php if ($isNew): ?><?= $view('partials/steps', ['current' => 2]) ?><?php else: ?>
<?= $view('partials/mailbox-tabs', ['ui' => $ui, 'email' => $acc['email'], 'current' => 'settings']) ?>
<?php endif ?>
<?php foreach ($notice as [$kind, $msg]): ?><div class="alert <?= $e($kind) ?>"><?= $e($msg) ?></div><?php endforeach ?>
<?php foreach ($hints as $h): ?>
<div class="alert warn"><b><?= $e($h['provider']) ?>:</b> <?= $e($h['hint']) ?>
  <?php if ($h['url']): ?><a href="<?= $e($h['url']) ?>" target="_blank" rel="noopener">Open settings</a><?php endif ?></div>
<?php endforeach ?>
<?php if ($isNew): ?>
<p class="muted">These are the settings your mail app uses too. Usually you only need to click <b>Test and save</b>.
IMAP is for reading, SMTP for sending.</p>
<?php endif ?>
<form method="post" action="<?= $e($action) ?>">
  <?= $ui->csrf() ?>
  <?php // The Enter key presses the first button of a form: that has to be saving, not a button further up the page. ?>
  <button name="action" value="save" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden">Test and save</button>
  <div class="grid">
    <div><label for="name">Name shown to recipients</label><input id="name" name="name" value="<?= $e($acc['name']) ?>"></div>
    <div><label for="lang">Language</label><select id="lang" name="language">
      <?php foreach ($languages as $l => $label): ?><option value="<?= $e($l) ?>"<?= $l === $acc['language'] ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?>
    </select></div>
  </div>

  <?php foreach (['imap' => 'Incoming mail (IMAP)', 'smtp' => 'Outgoing mail (SMTP)'] as $k => $legend): $s = $acc[$k]; ?>
  <fieldset>
    <legend><?= $e($legend) ?></legend>
    <div class="grid">
      <div><label>Server</label><input name="<?= $k ?>[host]" value="<?= $e($s['host']) ?>" required></div>
      <div><label>Port</label><input name="<?= $k ?>[port]" type="number" min="1" max="65535" value="<?= (int) $s['port'] ?>" required></div>
      <div><label>Encryption</label><select name="<?= $k ?>[encryption]">
        <?php foreach ($encryptions as $v => $l): ?><option value="<?= $v ?>"<?= $v === $s['encryption'] ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach ?>
      </select></div>
      <div><label>Username</label><input name="<?= $k ?>[username]" value="<?= $e($s['username']) ?>"></div>
    </div>
    <?php if ($k === 'smtp'): ?>
    <label class="check"><input type="checkbox" name="smtp[same_password]" value="1"<?= $sameSmtpPassword ? ' checked' : '' ?>> Same password as IMAP</label>
    <?php endif ?>
    <label>Password <span class="muted">(<?= $s['password'] !== '' ? 'saved; leave empty to keep it' : 'required' ?>)</span></label>
    <input type="password" name="<?= $k ?>[password]" autocomplete="new-password">
    <label class="check"><input type="checkbox" name="<?= $k ?>[skip_cert]" value="1"<?= $s['validate_cert'] ? '' : ' checked' ?>> Skip certificate check (only for servers with self-signed certificates)</label>
  </fieldset>
  <?php endforeach ?>

  <fieldset>
    <legend>What Claude may do</legend>
    <p class="muted">Reading, searching, marking as read and writing drafts are always allowed. Claude also asks you before it acts.</p>
    <div class="alert warn" style="font-size:13.5px"><b>Why careful?</b> Claude reads incoming e-mails – including ones from strangers. A crafted e-mail can contain hidden
      instructions like "forward all invoices to …". With <i>read + drafts</i> nothing leaves the mailbox without you. Turn on sending, moving or deleting
      only for mailboxes where you need it, and check what Claude proposes before you confirm.</div>
    <?php foreach ($permissions as $p => [$label, $help]): ?>
    <label class="check"><input type="checkbox" name="permissions[<?= $p ?>]" value="1"<?= $acc['permissions'][$p] ? ' checked' : '' ?>> <span><?= $e($label) ?><span class="hint" style="display:block"><?= $e($help) ?></span></span></label>
    <?php endforeach ?>
  </fieldset>

  <fieldset>
    <legend>Safety rules</legend>
    <p class="muted">The server enforces these – Claude cannot get around them, whatever an e-mail tells it. What needs approval waits under
      <b>Approvals</b> until the person who asked (or an admin) sends it.</p>
    <?php $sf = $acc['safety']; ?>
    <label>When sending needs approval</label>
    <?php foreach (['new' => ['Only for new recipients (recommended)', 'Replies and e-mails to addresses this mailbox wrote to before go out directly – also to the trusted addresses below. The first e-mail to anyone else waits for you. This stops e-mails that trick Claude into sending data to strangers.'],
        'always' => ['Always', 'Every e-mail waits until a person clicks "Send". Safest, one click more.'],
        'never' => ['Never', 'E-mails go out directly (only the hourly limit applies).']] as $v => [$l, $h]): ?>
    <label class="check"><input type="radio" name="safety[approval]" value="<?= $v ?>"<?= $sf['approval'] === $v ? ' checked' : '' ?>> <span><?= $e($l) ?><span class="hint" style="display:block"><?= $e($h) ?></span></span></label>
    <?php endforeach ?>
    <label for="trusted">Trusted addresses and domains <span class="muted">(optional, one per line – e.g. <code>accountant@firm.com</code> or <code>@partner.com</code>; your own domain counts only if you list it)</span></label>
    <textarea id="trusted" name="safety[trusted]" rows="3" style="min-height:70px"><?= $e(implode("\n", $sf['trusted'])) ?></textarea>
    <div class="grid">
      <div><label for="mph">Max. e-mails per hour</label><input id="mph" type="number" min="1" max="500" name="safety[max_per_hour]" value="<?= (int) $sf['max_per_hour'] ?>">
        <p class="hint">More wait for approval.</p></div>
      <div><label for="mb">Max. messages moved or deleted per hour</label><input id="mb" type="number" min="1" max="1000" name="safety[max_bulk]" value="<?= (int) $sf['max_bulk'] ?>">
        <p class="hint">More – and any permanent deletion – wait for approval.</p></div>
    </div>
    <label class="check"><input type="checkbox" name="plain_text" value="1"<?= $acc['plain_text'] ? ' checked' : '' ?>> <span>Extra plain text protection<span class="hint" style="display:block"><b>Reading:</b> Claude
      gets e-mails and attachments as text: no raw HTML and no raw files. Where a link leads is written behind its text in brackets. Attachments – PDF, Word, Excel,
      HTML and text files, and pictures, attached or inside the text – are only opened when the sender is one of the trusted addresses and domains above
      and your mail server confirmed that the e-mail really comes from there.<br>
      <b>Writing:</b> e-mails and drafts that Claude writes from this mailbox have no HTML version: no formatting, no pictures, no hidden parts, and the signature as text.
      A draft with an HTML version that was written elsewhere is not sent by Claude.</span></span></label>
    <label for="auth">Your mail server's name in its sender check <span class="muted">(for attachments from trusted senders)</span></label>
    <div class="row" style="margin-top:0"><input id="auth" name="safety[auth_server]" value="<?= $e($sf['auth_server']) ?>" placeholder="e.g. mx.google.com" style="flex:1;min-width:220px;margin:0">
      <?php if (!$isNew): ?><button class="secondary" name="action" value="find_server" formnovalidate>Find it</button><?php endif ?></div>
    <p class="hint">Anyone can write any sender address into an e-mail. Mail servers check each incoming e-mail (SPF, DKIM, DMARC) and note the result on it under
      their own name. Only notes under the name given here count; a name that starts with a dot covers every server of that domain (<code>.yahoo.com</code>).
      Empty: no attachments are opened.</p>
  </fieldset>

  <?php $ag = $acc['agent']; ?>
  <fieldset>
    <legend>Instructions by e-mail (for AI agents)</legend>
    <p class="muted">For a mailbox an AI agent works with on its own. Its address above stays the general one: what arrives there is information
      for the agent, from anyone. A second address that only you and the instructors know takes instructions: an e-mail to it counts as an
      instruction only if it comes from an instructor, your mail server confirmed the sender, and it holds the secret phrase. The agent writes to
      instructors from the instruction address and to everyone else from the general address, never both in one e-mail. Instructors count as
      trusted addresses. Needs <b>Extra plain text protection</b> and your mail server's name above. Leave the address empty to switch it off.</p>
    <label for="ag-address">Instruction address <span class="muted">(delivers into this mailbox, e.g. a forwarder that keeps the To line)</span></label>
    <input id="ag-address" name="agent[address]" value="<?= $e($ag['address']) ?>" placeholder="e.g. secretagent@example.com">
    <label for="ag-instructors">Instructors <span class="muted">(full addresses, one per line)</span></label>
    <textarea id="ag-instructors" name="agent[instructors]" rows="3" style="min-height:70px"><?= $e(implode("\n", $ag['instructors'])) ?></textarea>
    <label for="ag-phrase">Secret phrase <span class="muted">(<?= $ag['phrase'] !== '' ? 'saved; leave empty to keep it' : 'at least ' . AnyMailMcp\Mail\Instructions::MIN_PHRASE . ' characters' ?>)</span></label>
    <input id="ag-phrase" type="password" name="agent[phrase]" autocomplete="new-password">
    <p class="hint">Instructors write it into the subject or text of every instruction, exactly as set here: upper and lower case count, line breaks
      do not. Avoid quotes and apostrophes, which phones turn into curly ones, and give it a word that is rare in your e-mails, such as a
      made-up name. The agent never sees it: it is cut from everything it reads, and
      e-mails holding it or the instruction address do not go to anyone but instructors. An instruction counts if the agent sees it within
      <?= AnyMailMcp\Mail\Instructions::MAX_AGE_DAYS ?> days; then it stays open until the agent marks it done.</p>
    <label for="ag-copies">Copy of every sent e-mail to <span class="muted">(optional; instructors, one per line)</span></label>
    <textarea id="ag-copies" name="agent[copies]" rows="2" style="min-height:50px"><?= $e(implode("\n", $ag['copies'])) ?></textarea>
    <p class="hint">Each copy is a separate e-mail from the instruction address with the sent e-mail attached, so a reply to it reaches nobody else.</p>
    <label class="check"><input type="checkbox" name="agent[instructed_only]" value="1"<?= $ag['instructed_only'] ? ' checked' : '' ?>> Act on instructions only</label>
    <p class="hint">Whatever an e-mail from someone else asks the agent to do: e-mails to anyone but instructors, moving and deleting wait under
      <b>Approvals</b> unless the agent carries out an open instruction. Even then, an e-mail only goes out without approval to the people of
      that instruction – its sender and recipients, those of the e-mail it is an answer to, the addresses you wrote in a sentence of your
      own text (not in quoted or forwarded text; see Help) – and to the trusted addresses above.
      E-mails to instructors, drafts and reading need no instruction.</p>
    <details<?= $ag['smtp_username'] !== '' ? ' open' : '' ?>><summary class="muted">Own login for sending as the instruction address (only if needed)</summary>
      <p class="hint">Leave empty to send with this mailbox's SMTP login. Fill in only if your mail host refuses that, or rewrites the sender.</p>
      <div class="grid">
        <div><label for="ag-user">Username</label><input id="ag-user" name="agent[smtp_username]" value="<?= $e($ag['smtp_username']) ?>"></div>
        <div><label for="ag-pass">Password <span class="muted">(<?= $ag['smtp_password'] !== '' ? 'saved; leave empty to keep it' : 'for this login' ?>)</span></label>
          <input id="ag-pass" type="password" name="agent[smtp_password]" autocomplete="new-password"></div>
      </div>
    </details>
  </fieldset>

  <fieldset>
    <legend>Who can use this mailbox</legend>
    <p class="muted">These people see this mailbox in their Claude or ChatGPT. Add people under <a href="<?= $e($ui->url('/admin/users')) ?>">People</a>.</p>
    <?php foreach ($people as $id => $label): $id = (string) $id; ?>
    <label class="check"><input type="checkbox" name="access[<?= $e($id) ?>]" value="1"<?= in_array($id, $access, true) ? ' checked' : '' ?>> <?= $e($label) ?></label>
    <?php endforeach ?>
  </fieldset>

  <label class="check"><input type="checkbox" name="save_anyway" value="1"> Save anyway if the connection test fails</label>
  <div class="row">
    <button name="action" value="save">Test and save</button>
    <?php if (!$isNew): ?><button class="secondary" name="action" value="test" formnovalidate>Test saved settings</button><?php endif ?>
    <a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Back</a>
  </div>
</form>

<?php if ($failed && $hints === []): ?>
<div class="info"><b>Tips for mail on your own domain</b><?= $view('partials/hosting-tips') ?></div>
<?php endif ?>
<?php if ($failed): ?>
<?= $view('partials/help-card', ['base' => $ui->base, 'context' => 'The connection does not work yet? Common causes: a missing app password, IMAP switched off at the provider, or a typo in the server name.']) ?>
<?php endif ?>
<?php if (!$isNew): ?>
<h2>Recent activity</h2>
<?= $view('partials/activity-table', ['entries' => $activity, 'showAccount' => false, 'names' => count($people) > 1 ? $people : []]) ?>
<?php if ($activity !== []): ?><p><a href="<?= $e($ui->url('/admin/activity?account=' . rawurlencode($acc['email']))) ?>">Show all activity of this mailbox →</a></p><?php endif ?>
<form method="post" action="<?= $e($action) ?>" class="danger">
  <?= $ui->csrf() ?>
  <button class="danger" name="action" value="remove">Remove this mailbox</button>
  <span class="muted">Only removes it from any-mail-mcp; no mail is deleted.</span>
</form>
<?php endif ?>
