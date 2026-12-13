# any-mail-mcp-php

**Give Claude and ChatGPT access to the mail on your own domain – pure PHP, runs on the same web hosting as your mailboxes. No Node, no Docker.**

Gmail and Outlook have ready-made connectors; mailboxes at Plesk, cPanel, Infomaniak, Hostpoint or your own mail server don't. any-mail-mcp fills that gap: it speaks plain IMAP/SMTP, so it works with any standard mail server (the big providers work too).

> Status: work in progress, not ready for use yet. See [docs/ROADMAP.md](docs/ROADMAP.md).

## What it will do

- Remote MCP server with OAuth 2.1 (dynamic client registration) – add it in claude.ai or ChatGPT by pasting one URL
- Any IMAP/SMTP mail server – built for self-hosted and web-hosting mail, several accounts per installation
- Read, search, threads, flags, folders, drafts, send/reply/forward with attachments, calendar invites, signatures
- Safe by default: drafts instead of sending, every write permission switchable, action log
- Setup in the browser: upload the ZIP, open the site, enter your mail address – servers are detected automatically

## Requirements

PHP 8.2+ with `openssl`, `mbstring`, `json`, `sodium`, `iconv`; optional `curl`, `gd`, `zip`, `dom`. No `ext-imap` needed. HTTPS.

## Install

1. Create a (sub)domain, e.g. `mail-ai.example.com`, with HTTPS (Let's Encrypt) and **PHP 8.2 or newer switched on**.
   Plesk: new subdomains can start with PHP off – *Websites & Domains → the subdomain → PHP → "PHP support"*. If you see PHP source code instead of a page, PHP is off.
2. Upload the release ZIP and extract it so that `index.php` sits in the document root (Plesk: set the document root to `<subdomain>/any-mail-mcp` and extract the ZIP in `<subdomain>/`).
3. Open the site within one hour: it runs a server check, asks for an admin password and helps you add your mailbox.
4. Copy the connector URL shown in the admin area into Claude (Settings → Connectors) or ChatGPT.

## Development

```sh
composer install
docker run -d --name amm-greenmail -p 3465:3465 -p 3993:3993 \
  -e GREENMAIL_OPTS='-Dgreenmail.setup.test.all -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.users=alice:secret@example.test,bob:secret@example.test -Dgreenmail.users.login=email' \
  greenmail/standalone:2.1.3
vendor/bin/phpunit
```

With shell access an installation can also be configured from the command line: `php bin/amm set-password`, `php bin/amm add-account`, `php bin/amm test <email>`.

## Help with setup

Prefer not to do it yourself? [sidefyn](https://sidefyn.ch) installs and hosts any-mail-mcp for you and helps you bring Claude into your daily work – write to info@sidefyn.ch.

## License

MIT – made by [sidefyn](https://sidefyn.ch) in Bern, Switzerland.
