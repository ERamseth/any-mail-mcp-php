# Roadmap to v1.0

Origin: private single-installation server (v1.4). This repo is a fresh, generic rewrite of it.

## Phase 1 – Generic core ✅
- [x] Layout: one folder to upload into a web root; `src/`, `vendor/`, `data/` blocked by `.htaccess`, front controller `index.php`
- [x] Config + state in `data/` (or `<app>-data` next to the app folder, or `ANY_MAIL_MCP_DATA`); state files PHP-guarded
- [x] IMAP via `directorytree/imapengine` (no `ext-imap`) with MOVE fallback and UID EXPUNGE; own SMTP client (ssl/starttls/none, optional cert check)
- [x] OAuth 2.1: dynamic client registration (RFC 7591), PKCE S256, rotating refresh tokens; redirect hosts allow-listed (claude.ai, claude.com, chatgpt.com, localhost)
- [x] Discovery documents (RFC 8414, RFC 9728) generated from the installation's own URL
- [x] Admin password (password_hash) with login rate limit; optional static API tokens (hashed)
- [x] Tools ported and consolidated to 18 (with MCP annotations); server texts in English and German per account
- [x] Signatures per account, logos linked from the installation (optional inline), rotating variants
- [x] Mail passwords encrypted at rest (sodium secretbox, key in its own file) – pulled forward from phase 4
- [x] CLI `bin/amm` (admin password, accounts, connection test, tokens) until the web setup exists
- [x] PHPUnit: unit tests + integration tests against GreenMail + full HTTP connector flow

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
- [ ] CSRF protection, strict CSP, security headers
- [ ] Run the test suite in CI (GitHub Actions service container with GreenMail)
- [ ] Release workflow: ZIP with `vendor/` included
- [ ] Docs: install, update, security notes, FAQ; screenshots
- [ ] Review history for personal data before going public

## Phase 5 – Migrate sidefyn's own installation
- [ ] mail-mcp.sidefyn.ch runs the public release; private repo keeps only deployment + data
