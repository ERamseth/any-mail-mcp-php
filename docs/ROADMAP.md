# Roadmap to v1.0 (released)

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

## Phase 2 – Setup wizard (`/setup`) ✅
- [x] Requirement check (PHP version, extensions, writable data dir, data dir not web-readable, HTTPS)
- [x] Admin password
- [x] Add account: e-mail + password → server autodetect (autoconfig.<domain>, /.well-known/autoconfig, Thunderbird ISPDB, ISPDB of the MX provider, SRV records RFC 6186/8314, host-name guess) → live connection test (IMAP + SMTP)
- [x] Folder detection (Sent/Drafts/Trash) shown in the connection test
- [x] Locks itself after completion; an unfinished setup locks after one hour (reopen by deleting data/admin.php)

## Phase 3 – Admin area
- [x] Accounts (add/edit/test/remove), permissions per account (send, move, delete, folders)
- [x] Signature editor: visual editor, logo upload, rotating variants
- [x] "Connect" page: URL to copy + steps for claude.ai, Claude Desktop/Code, ChatGPT
- [x] Action log (what was sent/moved/deleted, by which client), statistics
- [x] Active connections: list and revoke OAuth clients; create/delete static access tokens; change admin password

## Done along the way
- [x] Code cleanup: MailService split into MailService/Outbox/Invites; admin area as small controllers + plain-PHP templates; account form drafts kept server-side (no passwords in hidden fields)
- [x] Tests for setup + admin (browser flow) and autodetection
- [x] sidefyn branding: colors, footer credit with logo, "help with setup" link, README section

## Phase 4 – Hardening and release
- [x] CSRF protection, strict CSP, security headers
- [x] Run the test suite in CI (GitHub Actions service container with GreenMail)
- [x] Release workflow: ZIP with `vendor/` included (push a `v*` tag)
- [x] Docs: install, update, security notes, nginx, FAQ in the in-app guide
- [x] Screenshots in the README (demo data)
- [x] Review history for personal data before going public

## Phase 5 – Migrate sidefyn's own installation
- [x] sidefyn's own mailboxes run on the public release (any-mail.sidefyn.ch)

- Done: activity log (/admin/activity, per mailbox), mailbox status with unread counts on the overview, signature editor with logo upload.
- Done: teams – logins per person (admin/user), mailbox access per person, invitation links, personal signatures, per-person connections and activity. Old single-password installs become login "admin".
- Done: statistics page (per day, person, app, mailbox, action; counts only, 400 days).
- Done: security hardening (password change signs out apps, per-login limits, HSTS, pinned site address, data folder moves out of the web root, token expiry, session max age, prompt-injection hint).
- Done: prompt-injection protection (approvals for new recipients, limits, hidden-text removal, content markers).
