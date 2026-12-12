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

## License

MIT – made by [sidefyn](https://sidefyn.ch) in Bern.
