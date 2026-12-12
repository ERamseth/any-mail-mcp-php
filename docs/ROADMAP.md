# Roadmap to v1.0

Origin: private single-installation server (v1.4). This repo is a fresh, generic rewrite of it.

## Phase 1 – Generic core
- [ ] Layout: one folder to upload into a web root; `src/` and `data/` blocked by `.htaccess` (and checked by setup)
- [ ] Config + state in `data/` (or a directory above the web root when writable)
- [ ] IMAP via `directorytree/imapengine` (no `ext-imap`), SMTP via own client or `symfony/mailer`
- [ ] OAuth 2.1: dynamic client registration (RFC 7591), PKCE, refresh tokens; redirect URIs limited to an allow-list (claude.ai, chatgpt.com, localhost)
- [ ] Discovery documents generated from the installation's own URL
- [ ] Admin password (password_hash) instead of a shared token; login rate limit
- [ ] All MCP tools ported (21 tools of v1.4), English texts, German translation
- [ ] Signatures per account, logos linked from the installation (optional inline)

## Phase 2 – Setup wizard (`setup.php`)
- [ ] Requirement check (PHP version, extensions, writable data dir, data dir not web-readable, HTTPS)
- [ ] Admin password
- [ ] Add account: e-mail + password → server autodetect (Thunderbird ISPDB, autoconfig.<domain>, SRV records RFC 6186, MX guess) → live connection test (IMAP + SMTP)
- [ ] Folder detection (Sent/Drafts/Trash via SPECIAL-USE)
- [ ] Locks itself after completion

## Phase 3 – Admin area
- [ ] Accounts (add/edit/test/remove), permissions per account (send, move, delete, folders)
- [ ] Signature editor with logo upload and live preview
- [ ] "Connect" page: URL to copy + steps for claude.ai, Claude Desktop/Code, ChatGPT
- [ ] Action log (what was sent/moved/deleted, by which client)
- [ ] Active connections: list and revoke OAuth tokens

## Phase 4 – Hardening and release
- [ ] Mail passwords encrypted at rest (sodium secretbox, key outside the config file)
- [ ] CSRF protection, strict CSP, security headers
- [ ] PHPUnit tests (MIME building, search parsing, OAuth flow) + IMAP integration test against GreenMail in CI
- [ ] Release workflow: ZIP with `vendor/` included
- [ ] Docs: install, update, security notes, FAQ; screenshots
- [ ] Review history for personal data before going public

## Phase 5 – Migrate sidefyn's own installation
- [ ] mail-mcp.sidefyn.ch runs the public release; private repo keeps only deployment + data
