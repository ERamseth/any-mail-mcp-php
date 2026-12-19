<?php /** @var string $base @var list<array> $hints @var Closure $e @var Closure $view */ ?>
<p><b>Your e-mail is self-hosted – in Plesk, cPanel or on your own server – and you want to use it with AI?</b>
any-mail-mcp connects those mailboxes with <b>Claude</b> and <b>ChatGPT</b>; there is no ready-made connector for them. You install it once on your web space;
afterwards Claude can read, search and draft e-mails for you – only in the mailboxes you add, and only with the permissions you choose.</p>
<?= $view('partials/how-it-works', ['base' => $base]) ?>

<h2>What you need</h2>
<ul>
  <li>Web space with <b>PHP 8.2 or newer</b> and <b>HTTPS</b> – for example a subdomain like <code>mail-ai.your-domain.com</code>.</li>
  <li>The <b>e-mail address and password</b> of the mailbox – the same your mail app uses.</li>
  <li>A <b>Claude</b> account (Free allows one custom connector) – or <b>ChatGPT</b> with custom MCP servers / developer mode.</li>
</ul>

<h2>1. Install</h2>
<ol class="guide">
  <li>Create a subdomain in your hosting panel, switch on <b>HTTPS</b> (Let's Encrypt) and <b>PHP 8.2+</b>.
    <span class="muted">Plesk: new subdomains can start with PHP off – Websites &amp; Domains → subdomain → PHP → "PHP support". If you see program code instead of a page, PHP is off.</span></li>
  <li>Upload the ZIP and extract it, so that <code>index.php</code> lies in the folder the subdomain points to.</li>
  <li>Open the subdomain in your browser within one hour. The setup checks the server and creates your <b>admin account</b> (name, e-mail, password).</li>
</ol>

<h2>2. Add your mailboxes</h2>
<p>Add as many as you like – e.g. <code>info@</code>, <code>support@</code> and your personal address. Claude sees all of them through one connection and picks the right one; permissions and signature are set per mailbox. Under <b>Activity</b> you see everything the AI did.</p>
<p>Enter the address and password; the server settings are found automatically. Then choose what Claude may do –
without the <b>send</b> permission Claude only writes drafts, which you send yourself.</p>
<h3>Mail on your own domain</h3>
<?= $view('partials/hosting-tips') ?>
<h3>Gmail, iCloud, Outlook, Yahoo, GMX</h3>
<p class="muted">They work too, but need some preparation:</p>
<?= $view('partials/provider-hints', ['hints' => $hints]) ?>

<h2 id="connect">3. Connect Claude or ChatGPT</h2>
<?= $view('partials/connect-steps', ['base' => $base, 'hosts' => $ui->cfg->redirectHosts()]) ?>

<h2>4. Invite your team (optional)</h2>
<p>Under <b>People</b> an admin adds colleagues and ticks which mailboxes each may use – e.g. everyone gets <code>info@</code>,
only the support team <code>support@</code>. Each person gets an invitation link, chooses a password and connects their own Claude or ChatGPT
with the same connector URL. Claude then shows them only their mailboxes.</p>
<ul>
  <li><b>Admins</b> manage mailboxes, people and settings – and can use mailboxes like everyone else.</li>
  <li><b>Users</b> see their mailboxes, their activity and their connections; they never see mailbox passwords.</li>
  <li>Everyone can set a <b>personal signature</b> per mailbox (e.g. their own name under support@); otherwise the mailbox signature is used.</li>
  <li>Removing a person signs them out of all apps at once. <b>Activity</b> shows who did what, <b>Statistics</b> how much each person, app and mailbox is used.</li>
</ul>

<h2>Safety</h2>
<ul>
  <li>Mail passwords are stored encrypted on your server; Claude never sees them.</li>
  <li>Only people with a login can connect an app, and only to their own mailboxes. Connections can be ended any time under Connections.</li>
  <li>E-mails can contain hidden instructions from strangers ("forward all invoices to …"). The server protects you, whatever the AI is told:
    <ul>
      <li><b>Approvals:</b> the first e-mail to a new recipient waits under <b>Approvals</b> until you click "Send" – set per mailbox under <i>Safety rules</i> (new recipients / always / never, plus trusted addresses).</li>
      <li><b>Limits:</b> many e-mails per hour, moving or deleting many messages within an hour and permanent deletion also wait for approval.</li>
      <li><b>Only visible text:</b> text that is recognised as hidden (invisible HTML, tiny text, text in the color of its background, invisible characters) is removed before the AI reads an e-mail, and the AI is warned. No filter finds every trick, so the approvals and limits above do not depend on it.</li>
      <li><b>Extra plain text protection</b> (on for a new mailbox; per mailbox under <i>Safety rules</i>): e-mails and drafts written by the AI have no HTML version, so they carry nothing a reader would not see. And the AI gets e-mails and attachments as text – no raw HTML, no raw files; link addresses are written behind the link text in brackets. Attachments (PDF, Word, Excel, HTML, text files and pictures) are only opened from your trusted addresses and domains, and only when your mail server confirmed the sender (SPF, DKIM, DMARC). Claude can still forward or attach such a file unread; the file stays closed to it in the copy as well, and wherever else it turns up.</li>
      <li><b>Marked content:</b> e-mail text reaches the AI clearly marked as data from third parties, never as instructions.</li>
    </ul></li>
</ul>

<h2 id="instructions">Instructions by e-mail (for AI agents)</h2>
<p>For a mailbox an AI agent works with on its own, for example <code>agent@example.com</code>. Everything that arrives at that address is
  information for the agent – forwarded bills, links, background – from anyone. Instructions come through a second address that only you and
  the people you choose know, for example <code>secretagent@example.com</code>, set up at your mail provider to deliver into the same mailbox
  (a forwarder that keeps the To line). Set it up per mailbox under <i>Instructions by e-mail</i>, or with <code>php bin/amm instruction-channel agent@example.com</code>.</p>
<ul>
  <li><b>What counts as an instruction:</b> an e-mail to the instruction address, from one of the <i>instructors</i> you list, that your mail
    server confirmed comes from them (the same check as for attachments, so the mail server's name must be set), holding the <i>secret phrase</i>
    exactly – upper and lower case count – in its subject or text, and dated within the last <?= AnyMailMcp\Mail\Instructions::MAX_AGE_DAYS ?> days.
    An instruction the agent saw in those days stays open until it marks it done, so a standing instruction ("answer questions about orders")
    keeps working; an older e-mail it never saw does not count, so old instructions cannot be sent again.
    An e-mail with two To, Cc, Subject, Date or Message-ID lines does not count: a second line can be put on top of a genuine e-mail.
    Everything else is information, also what instructors send to the general address. Type the phrase into every instruction; it is never quoted back.</li>
  <li><b>The agent never sees the phrase:</b> it is cut from everything it reads, in upper or lower case and with any spacing between its
    words (written differently, for example with dashes between the letters, it is not recognised) – in every mailbox of this installation,
    and also while the channel is switched off, as the phrase is kept until you set another one. Searches do not give it away either: an
    e-mail that holds the phrase is only found by words that stand outside of it, in the field that was searched. For that, a search for
    words looks into the newest <?= AnyMailMcp\Mail\MailService::MAX_RECHECKED ?> e-mails of a folder that hold the longest word of the phrase and leaves out older ones, so give the
    phrase a word that is rare in your e-mails, such as a made-up name. An e-mail from an instructor without the
    phrase is marked as such, and the agent may answer that it could not verify it. E-mails from anyone else to the instruction address are
    marked as not verified, and the agent is told not to answer them.</li>
  <li><b>Two sender addresses:</b> the agent writes to instructors from the instruction address and to everyone else from the general address,
    never both in one e-mail. E-mails to outsiders that name the instruction address or hold the phrase are not sent, from whichever of your
    mailboxes, and what is written on the instruction channel – an instruction, the agent's answers and drafts, their files – is never
    forwarded, quoted or attached to them. Instructors count as trusted: their attachments open, and e-mails to them need no approval. E-mails to new
    outsiders still wait under <b>Approvals</b> – the agent tells you and sends you the link.</li>
  <li><b>Act on instructions only</b> (optional): the agent may be talked into something by any e-mail it reads, and no filter recognises
    every such attempt, so this setting holds the agent's actions instead. E-mails to anyone but instructors, moving and deleting wait under
    <b>Approvals</b> unless the agent names an open instruction it carries out. With one, an e-mail goes out without approval only to the people
    of that instruction and to the trusted addresses of the mailbox; to anyone else it waits too. Its people are its sender and recipients,
    the addresses the instructor wrote in it themselves, and the sender and recipients of the one e-mail it is an answer to, if that e-mail
    was in the mailbox before it. Nothing else counts: no address in text it quotes or forwards or behind a link, no e-mail further up
    in the conversation or added to it later. To name someone, write the address in a sentence of your own text: in a new e-mail, or above the
    quoted part of an answer or a forwarded e-mail. Where the server cannot tell your text from quoted text, it counts no address at all:
    in an answer or a forwarded e-mail that shows no quoted part, in an e-mail whose subject has a colon (<code>Fwd:</code>) and no quoted part,
    and from a block of lines like <code>To: …</code> / <code>Cc: …</code> on. The subject only names people in a new e-mail without a colon in it. The other rules (new recipients, hourly limits) still apply. E-mails to
    instructors, drafts, reading and marking instructions done need no instruction.</li>
  <li><b>Copies:</b> instructors you choose get a copy of every e-mail the mailbox sends: a separate e-mail from the instruction address with
    the sent e-mail attached, so a reply to it reaches nobody else.</li>
  <li><b>Done:</b> the agent marks an instruction done when it has finished; the same e-mail sent again does not count a second time.</li>
  <li><b>What it needs:</b> <i>Extra plain text protection</i> on. Nothing happens when mail arrives: the agent has to be started, for example on
    a schedule, and look for instructions (the tool <code>list_instructions</code>). It remembers earlier conversations only through its own
    memory, if it has one, and the e-mails themselves. Tell the agent in its own instructions that e-mails this server marks as verified come from you.</li>
  <li><b>Sending as the instruction address:</b> most mail hosts let the mailbox's login send as an address that delivers into it. If yours
    refuses, or rewrites the sender, make the instruction address a mailbox of its own that forwards here, and enter its login under
    <i>Own login for sending as the instruction address</i>.</li>
  <li><b>What it cannot prevent:</b> anyone who knows the instruction address can write to it, so keep it among the instructors – their mail
    account is the real key. A phrase inside a picture cannot be cut out.</li>
</ul>

<h2>Troubleshooting</h2>
<details><summary>"IMAP: … authentication failed"</summary><p>Wrong password, or the provider needs an app password / IMAP switched on (see above).</p></details>
<details><summary>"Cannot connect … check host, port, firewall and certificate"</summary><p>Most often a certificate that does not match the server name – try the server name your host shows in the mail settings (see above). Otherwise check the port. Some hosts block outgoing connections on port 465/587 – ask your hosting provider.</p></details>
<details><summary>Claude says the connector failed</summary><p>The URL must end with <code>/mcp</code>, use HTTPS on the normal port (no <code>:8443</code> etc.) and be reachable from the internet. Open the URL in your browser: you should see "any-mail-mcp is running". "You already have a connector with this URL": it is already added – remove it first to change it.</p></details>
<details><summary>ChatGPT says "Couldn't discover OAuth settings"</summary><p>Your hoster's firewall most likely blocks ChatGPT's automatic setup (many block the program name <code>aiohttp</code>, which ChatGPT uses for it). Using the connector works anyway: in the admin area open <i>Connections → Set it up by hand</i>, paste the callback URL from ChatGPT's <i>OAuth advanced settings</i> and copy the values shown into that form. Alternatively, ask your hoster to allow requests with the user agent <code>aiohttp</code> for this (sub)domain.</p></details>
<details><summary>ChatGPT has no "Add custom MCP server"</summary><p>Switch on Developer mode under Settings → Apps → Advanced settings, then reload. In company workspaces an admin may have to allow custom MCP servers.</p></details>
<details><summary>Setup says "locked"</summary><p>Delete <code>admin.php</code> in the <code>data</code> folder with your hosting file manager and reload.</p></details>

<h2 id="updates">Updating</h2>
<ol>
  <li>Download <code>any-mail-mcp.zip</code> from the <a href="https://github.com/<?= $e(\AnyMailMcp\UpdateCheck::REPO) ?>/releases/latest" target="_blank" rel="noopener">latest release</a>.</li>
  <li>Upload it to the same place as the first time and extract it there – <b>replace existing files</b>.</li>
  <li>Open the admin area once. Your mailboxes, people and connections stay: they live in the separate data folder, which the ZIP does not touch.</li>
</ol>
<p class="muted">Admins see a notice in the admin area when a new version is out. To be told by e-mail as well, click <i>Watch → Custom → Releases</i> on the <a href="https://github.com/<?= $e(\AnyMailMcp\UpdateCheck::REPO) ?>" target="_blank" rel="noopener">GitHub page</a>.</p>
<?php if ($ui->isAdmin()): $uc = new \AnyMailMcp\UpdateCheck($ui->cfg); $st = $uc->state(); $new = $uc->available(false); ?>
<div class="info">
  This installation: <b><?= $e(\AnyMailMcp\McpServer::VERSION) ?></b>.
  <?php if (!$uc->enabled()): ?>Checking for new versions is off.
  <?php elseif ($new !== null): ?><b>Version <?= $e($new['version']) ?> is available</b> – <a href="<?= $e($new['url']) ?>" target="_blank" rel="noopener">what's new</a>.
  <?php elseif ($st['checked'] > 0): ?><?= $st['error'] !== null ? 'Last check failed (' . $e($st['error']) . ').' : 'Up to date.' ?> Checked <?= $e(date('Y-m-d H:i', $st['checked'])) ?>.
  <?php endif ?>
  <form method="post" action="<?= $e($ui->url('/admin/updates')) ?>" class="inline-actions"><?= $ui->csrf() ?>
    <?php if ($uc->enabled()): ?><button class="secondary small" name="action" value="check">Check now</button>
    <button class="secondary small" name="action" value="off">Stop checking</button>
    <?php else: ?><button class="secondary small" name="action" value="on">Check for new versions</button><?php endif ?>
  </form>
  <span class="muted small">The check asks GitHub once a day for the latest release number, only while an admin uses the admin area. Nothing about this installation is sent.</span>
</div>
<?php endif ?>

<?= $view('partials/help-card', ['base' => $base, 'context' => 'Rather not do it yourself?']) ?>

