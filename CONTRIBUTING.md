# Contributing

Thanks for helping! Bug reports, ideas and pull requests are welcome.

## Principles

- **Runs on plain web hosting.** PHP 8.2+, no Node, no Docker, no extra services, no PHP extensions beyond the ones in the README. Upload a ZIP, done.
- **Safe by default.** Anything that writes, sends or deletes is off unless an admin switches it on. New features that let the AI act need a permission, show up in the activity log, and respect approvals.
- **No telemetry.** The installation only contacts the configured mail servers, the autoconfig lookups during setup, and – once a day while an admin uses the admin area, switchable off – the public GitHub API for the latest release number. Nothing about the installation is ever sent.
- **Plain language** in the admin area: written for the person who manages the mailboxes, not for developers.

## Development

```sh
composer install
docker run -d --name amm-greenmail -p 3465:3465 -p 3993:3993 \
  -e GREENMAIL_OPTS='-Dgreenmail.setup.test.all -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.users=alice:secret@example.test,bob:secret@example.test -Dgreenmail.users.login=email' \
  greenmail/standalone:2.1.3
vendor/bin/phpunit
php -S 127.0.0.1:8080 index.php   # then open http://127.0.0.1:8080
```

Integration tests run against GreenMail and skip themselves when it is not running; in CI they must pass.

## Pull requests

- One topic per pull request, with a test where it makes sense.
- `vendor/bin/phpunit` passes on PHP 8.2.
- Never commit `data/`, real mail addresses, passwords or tokens.
- For bigger changes, open an issue first so we can agree on the approach.

## Releases

Pushing a tag `vX.Y.Z` builds `any-mail-mcp.zip` (with `vendor/`) and publishes a GitHub release.
