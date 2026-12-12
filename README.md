# any-mail-mcp-php

**Give Claude and ChatGPT access to any IMAP/SMTP mailbox – pure PHP, runs on any web host. No Node, no Docker.**

> Status: work in progress, not ready for use yet. See [docs/ROADMAP.md](docs/ROADMAP.md).

## What it will do

- Remote MCP server with OAuth 2.1 (dynamic client registration) – add it in claude.ai or ChatGPT by pasting one URL
- Any mail provider via IMAP/SMTP, several accounts per installation
- Read, search, threads, flags, folders, drafts, send/reply/forward with attachments, calendar invites, signatures
- Safe by default: drafts instead of sending, every write permission switchable, action log
- Setup in the browser: upload the ZIP, open `setup.php`, enter your mail address – servers are detected automatically

## Requirements (planned)

PHP 8.2+ with `openssl`, `mbstring`, `json`; `gd` optional (image previews). No `ext-imap` needed.

## Development

```sh
composer install
docker run -d --name amm-greenmail -p 3465:3465 -p 3993:3993 \
  -e GREENMAIL_OPTS='-Dgreenmail.setup.test.all -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.users=alice:secret@example.test,bob:secret@example.test -Dgreenmail.users.login=email' \
  greenmail/standalone:2.1.3
vendor/bin/phpunit
```

Until the web setup exists, configure an installation from the command line: `php bin/amm set-password`, `php bin/amm add-account`, `php bin/amm test <email>`.

## License

MIT – made by [sidefyn](https://sidefyn.ch) in Bern.
