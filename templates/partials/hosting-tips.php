<?php /** @var Closure $e */ ?>
<ul>
  <li><b>Username</b> is almost always the full e-mail address, <b>password</b> the normal mailbox password (no app password needed).</li>
  <li><b>Server name:</b> the one your mail app uses, often <code>mail.your-domain.com</code>. Your hosting panel shows it, e.g. Plesk: Mail → the address → "Mail client settings"; cPanel: Email Accounts → "Connect Devices".</li>
  <li><b>Certificate error?</b> Many hosts have a certificate only for the server's own name, not for <code>mail.your-domain.com</code>. Use that server name instead (Plesk shows it in the mail settings, e.g. <code>server123.your-host.com</code>). Only tick "skip certificate check" if nothing else works.</li>
  <li><b>Ports:</b> IMAP 993 (SSL/TLS) and SMTP 465 (SSL/TLS) or 587 (STARTTLS).</li>
</ul>
