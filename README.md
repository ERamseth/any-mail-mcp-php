# any-mail-mcp-php

[![Any Mail MCP – PHP, Plesk & cPanel MCP server – quality and maintenance score on Glama](https://glama.ai/mcp/servers/dave2sidefyn/any-mail-mcp-php/badges/score.svg)](https://glama.ai/mcp/servers/dave2sidefyn/any-mail-mcp-php)

**Your e-mail is self-hosted – in Plesk, cPanel or on your own server – and you want to use it with AI. any-mail-mcp connects it to Claude and ChatGPT.**

Pure PHP: it runs on the same web hosting as your mailboxes. No Node, no Docker, no third-party service in between.

Gmail and Outlook have ready-made AI connectors; self-hosted mailboxes don't. any-mail-mcp fills that gap with plain IMAP/SMTP, so it works with any standard mail server (Plesk, cPanel, DirectAdmin, ISPConfig, Mailcow, Postfix/Dovecot …). The big providers work too.

<p align="center"><img src="assets/how-it-works.svg" alt="Claude or ChatGPT talks to any-mail-mcp on your web space, which reads and writes mail in your mailboxes over IMAP and SMTP." width="720"></p>

<p align="center"><img src="docs/screenshots/overview.png" alt="Admin overview: mailboxes with unread counts, who may use them, the connector URL" width="760"></p>

## What it does

- Remote MCP server with OAuth 2.1 (dynamic client registration) – add it in claude.ai by pasting one URL; ChatGPT and Claude Code once an admin allows them
- Any IMAP/SMTP mail server – built for self-hosted and web-hosting mail
- Multiple mailboxes per installation (info@, support@, personal …), one connector URL for all, permissions and signature per mailbox
- Admin area: mailbox status with unread counts, activity log of everything the AI did, visual signature editor with logo upload and rotating variants (one picked at random per e-mail)
- Statistics: actions per day, who uses it, which apps and mailboxes, what the AI does (counts only, 12 months)
- Teams: everyone signs in with their own login and connects their own Claude/ChatGPT; admins decide who may use which mailbox; personal signatures per mailbox; invitation links instead of shared passwords
- Read, search, threads, flags, folders, drafts, send/reply/forward with attachments, calendar invites, signatures
- Safe by default: drafts instead of sending, every write permission switchable, approvals for e-mails to new recipients, action log (details below)
- Setup in the browser: upload the ZIP, open the site, enter your mail address – servers are detected automatically

## Screenshots

<table>
<tr>
<td width="50%"><a href="docs/screenshots/approvals.png"><img src="docs/screenshots/approvals.png" alt="Approval of an e-mail to a new recipient"></a><br><b>Approvals</b> – e-mails to new recipients wait for a person</td>
<td width="50%"><a href="docs/screenshots/activity.png"><img src="docs/screenshots/activity.png" alt="Activity log"></a><br><b>Activity</b> – everything the AI did, per mailbox and person</td>
</tr>
<tr>
<td><a href="docs/screenshots/stats.png"><img src="docs/screenshots/stats.png" alt="Usage statistics"></a><br><b>Statistics</b> – who uses it, with which app</td>
<td><a href="docs/screenshots/signature-editor.png"><img src="docs/screenshots/signature-editor.png" alt="Visual signature editor"></a><br><b>Signatures</b> – visual editor, logo, rotating variants</td>
</tr>
</table>

<sub>Demo data: Acme Studio and all names and addresses are made up.</sub>

## Requirements

PHP 8.2+ with `openssl`, `mbstring`, `json`, `sodium`, `iconv`; optional `curl`, `gd`, `zip`, `dom`. No `ext-imap` needed. HTTPS.

## Install

1. Create a (sub)domain, e.g. `mail-ai.example.com`, with HTTPS (Let's Encrypt) and **PHP 8.2 or newer switched on**.
   Plesk: new subdomains can start with PHP off – *Websites & Domains → the subdomain → PHP → "PHP support"*. If you see PHP source code instead of a page, PHP is off.
2. Download `any-mail-mcp.zip` from the [latest release](https://github.com/dave2sidefyn/any-mail-mcp-php/releases/latest) (it includes all dependencies), upload it and extract it so that `index.php` sits in the document root (Plesk: set the document root to `<subdomain>/any-mail-mcp` and extract the ZIP in `<subdomain>/`).
   nginx without Apache behind it: see [docs/nginx.md](docs/nginx.md).
3. Open the site within one hour: it runs a server check, creates your admin account and helps you add your mailbox. Invite your team later under People.
4. Copy the connector URL shown in the admin area into Claude (Settings → Connectors) or ChatGPT.

With shell access you can also run `composer create-project --no-dev dave2sidefyn/any-mail-mcp-php mail-ai` and point the document root at the new folder.

**Update:** download the new ZIP and extract it over the old one (replace existing files). Your settings live in a separate data folder (`<app>-data` next to the app) and stay untouched. Admins see a notice in the admin area when a new release is out (the installation asks GitHub for the latest release number of this repository once a day; switch it off in the Guide under *Updating*, or for a whole server with `ANY_MAIL_MCP_NO_UPDATE_CHECK=1`). To get an e-mail as well, watch this repository's releases.

**ChatGPT says "Couldn't discover OAuth settings"?** Many hosters' firewalls (ModSecurity bot lists) block the user agent `aiohttp`, which ChatGPT uses only for its automatic setup. Open *Connections → Set it up by hand* in the admin area, paste ChatGPT's callback URL and copy the values into ChatGPT's *OAuth advanced settings* – the connector then works normally. Or ask your hoster to allow `aiohttp` for this (sub)domain.

## Development

```sh
composer install
docker run -d --name amm-greenmail -p 3465:3465 -p 3993:3993 \
  -e GREENMAIL_OPTS='-Dgreenmail.setup.test.all -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.users=alice:secret@example.test,bob:secret@example.test -Dgreenmail.users.login=email' \
  greenmail/standalone:2.1.3
vendor/bin/phpunit
```

With shell access an installation can also be configured from the command line: `php bin/amm set-password`, `php bin/amm add-account`, `php bin/amm test <email>`.

## Security

- Apps connect with OAuth 2.1 (PKCE S256, rotating refresh tokens); out of the box only Claude (claude.ai, claude.com) may register; an admin adds others, e.g. ChatGPT and apps on the same computer, with `php bin/amm set oauth_redirect_hosts '["claude.ai","claude.com","chatgpt.com","localhost","127.0.0.1"]'`. Tokens are stored hashed.
- Each person signs in with their own login; Claude only ever sees that person's mailboxes. Removing a person or changing a password signs out all their apps.
- Mail passwords are encrypted with libsodium; the key sits in its own file. Login passwords use `password_hash`.
- Failed sign-ins are limited per address (5 / 15 min) and per login (20 / 15 min) – no global lock anyone could trigger.
- Admin pages: CSRF tokens, HttpOnly + SameSite=Strict cookies (signed out after 8 h idle, 7 days at most), no JavaScript, strict CSP, HSTS, no framing.
- The data folder moves outside the web root by itself (`<app>-data` next to the app) whenever the hosting allows it; otherwise it stays protected by `.htaccess` and PHP guards, and admins see a hint.
- The site address is pinned on the first admin sign-in, so links never depend on the request's Host header.
- Protection against hidden instructions in e-mails (prompt injection), enforced by the server:
  - **Approvals:** e-mails to recipients the mailbox never wrote to wait until a person clicks "Send" (per mailbox: new recipients / always / never; trusted addresses and domains – nobody is trusted unless listed, the mailbox's own domain included). The approved e-mail is sent exactly as shown, and the page also lists what is sent along without being visible to the reader (link addresses, HTML comments and attributes, a differing plain-text version).
  - **Limits:** more than N e-mails per hour, moving or deleting more than N messages per hour, and permanent deletion wait for approval. An approved move or deletion only runs if the messages are still the ones that were listed.
  - **Only what a reader sees:** HTML that is recognised as hidden (display:none, tiny text, text in the color of its background, off-screen), a differing plain-text version and invisible Unicode characters are removed before the AI reads an e-mail; the AI gets a warning when something was hidden. No filter finds every trick, so the approvals and limits do not depend on it.
  - **Extra plain text protection** (on for a new mailbox, per mailbox), one switch for writing and reading:
    - *Writing:* e-mails and drafts written by the AI have no HTML version – no formatting, no pictures, the signature as text – so they carry nothing a reader would not see, and no HTML of an e-mail leaves the mailbox quoted in a reply or forward. A draft with an HTML version written elsewhere is not sent by the AI.
    - *Reading:* the AI gets e-mails and attachments as text – no raw HTML, no raw files; where a link leads is written behind its text (`our offer [https://example.com/offer]`). Attachments – PDF, Word, Excel, HTML, text files and pictures, attached or embedded – are only opened when the sender is a trusted address or domain of the mailbox and the mailbox's own mail server confirmed the sender in its `Authentication-Results` header (DMARC for the sender's domain, or DKIM/SPF aligned with it). This relies on the mail server checking incoming mail and removing forged headers under its own name. Only attached files are opened, not the parts an e-mail is written in. The AI can still forward or attach a closed file without opening it; the copy then carries the header `X-Unconfirmed-Attachments`, and its attachments stay closed to the AI as well – in Drafts, in Sent and in any other mailbox of this server. The server also remembers such a file by its fingerprint (`passed-on.php` in the data folder), so it stays closed when a mail program saves or sends the copy without that header.
  - **Marked content:** e-mail and attachment text reaches the AI between random markers that a sender cannot fake, labelled as data, not instructions.
- **Instructions by e-mail** (optional, per mailbox; for a mailbox an AI agent works with on its own): a second address that delivers into the mailbox and only the instructors know takes instructions; everything else is information. An e-mail counts as an instruction only if it is addressed to that address, comes from a listed instructor whose mail the mailbox's mail server confirmed (as above), holds a secret phrase exactly (case-sensitive; any run of spaces and line breaks counts as one space) in its subject or visible text, is dated within the last 7 days, and was not marked done before (copies sent again count as done, by Message-ID and by sender, date, subject and text). An instruction the server saw within those 7 days stays open until the agent marks it done (standing instructions); older e-mails it never saw do not count. An e-mail that carries one of To, Cc, Reply-To, Subject, Date or Message-ID twice does not count: a line put on top of a signed e-mail is not covered by its signature. The phrase is stored encrypted and cut from everything the AI reads, in any case, in every mailbox and also while the channel is switched off; a search only finds an e-mail that holds it by words outside of it, in the field that was searched, so the AI cannot spell it out by searching for pieces of it (a search for words looks into the newest 100 e-mails of a folder that hold the phrase's longest word, so the phrase should have a rare word). E-mails to instructors go out from the instruction address, to everyone else from the general address, never mixed; e-mails to others that name the instruction address or hold the phrase are refused, from whichever mailbox, and what is written on the channel – instructions, answers, drafts and their files – is never forwarded, quoted or attached to them. Instructors count as trusted senders. Optional **act on instructions only**: e-mails to anyone but instructors, moving and deleting wait for approval unless the agent names the open instruction it carries out (argument `instruction`); with one, e-mails go out without approval only to that instruction's people (its sender and recipients; addresses the instructor wrote in their own text – not in quoted or forwarded text, not behind links, and none at all where the server cannot tell the two apart; and the sender and recipients of the one e-mail it is an answer to, if that was in the mailbox before it) and the mailbox's trusted addresses. Chosen instructors get a copy of every sent e-mail as a separate e-mail from the instruction address with the original attached (`message/rfc822`). Needs Extra plain text protection. Tools `list_instructions` and `mark_instruction_done`; set up in the mailbox settings or with `php bin/amm instruction-channel <email>`.

## Contributing

Bug reports, ideas and pull requests are welcome – see [CONTRIBUTING.md](CONTRIBUTING.md). Security problems: [SECURITY.md](SECURITY.md).

## Help with setup

Prefer not to do it yourself? [sidefyn](https://sidefyn.ch) installs and hosts any-mail-mcp for you and helps you bring Claude into your daily work – write to info@sidefyn.ch.

## License

MIT – made by [sidefyn](https://sidefyn.ch).
