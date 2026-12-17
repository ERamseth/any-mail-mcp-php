<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Config;
use AnyMailMcp\Http;
use AnyMailMcp\OAuth;
use AnyMailMcp\Page;
use AnyMailMcp\Users;
use AnyMailMcp\View;

/** What every admin page needs: config, session, the signed-in person, URLs and page rendering. */
final class Ui
{
    public readonly Users $users;

    public function __construct(
        public readonly Config $cfg,
        public readonly OAuth $oauth,
        public readonly Session $session,
        public readonly string $base,
    ) {
        $this->users = new Users($cfg);
    }

    /** The signed-in person (normalized, see Users) or null. */
    public function user(): ?array
    {
        $id = $this->session->userId();
        return $id === null ? null : $this->users->get($id);
    }

    public function userId(): string
    {
        return (string) $this->session->userId();
    }

    public function isAdmin(): bool
    {
        return ($this->user()['role'] ?? null) === 'admin';
    }

    public function requireAdmin(): void
    {
        if (!$this->isAdmin()) {
            $this->message('Admins only', 'Only an admin can open this page.', 403);
        }
    }

    /** Signs a person out of every browser session and every connected app, and deletes their access tokens. */
    public function signOutEverywhere(string $id): void
    {
        $this->session->endAll($id);
        $this->oauth->revokeUser($id);
    }

    /** @return array<string, string> person id => name */
    public function userNames(): array
    {
        return array_map(fn ($u) => $u['name'], $this->users->all());
    }

    /**
     * Whose records a list page shows: people see their own; admins everyone's, or one person's (?person=id).
     * @param array<string, array> $all people by id
     */
    public function personFilter(array $all): ?string
    {
        if (!$this->isAdmin()) {
            return $this->userId();
        }
        return isset($_GET['person']) && isset($all[(string) $_GET['person']]) ? (string) $_GET['person'] : null;
    }

    /** Mailboxes the signed-in person sees in the admin area: all for admins, their own otherwise. */
    public function visibleAccounts(): array
    {
        $all = $this->cfg->accounts();
        return $this->isAdmin() ? $all : Users::accountsFor($this->user() ?? [], $all);
    }

    /** Pins the site address on the first admin sign-in over HTTPS (see Http::baseUrl). */
    public function pinPublicUrl(): void
    {
        $fixed = $this->cfg->get('public_url');
        if ((!is_string($fixed) || $fixed === '') && !Http::isLocal() && Http::isHttps($this->cfg) && $this->isAdmin()) {
            $this->cfg->set('public_url', Http::detectedBaseUrl($this->cfg));
            $this->cfg->save();
        }
    }

    /** The address this request came in on, when it differs from the pinned one (domain moved). */
    public function otherAddress(): ?string
    {
        $fixed = $this->cfg->get('public_url');
        $here = Http::detectedBaseUrl($this->cfg);
        return is_string($fixed) && $fixed !== '' && !Http::isLocal() && Http::isHttps($this->cfg) && rtrim($fixed, '/') !== $here ? $here : null;
    }

    /** Requests waiting for the signed-in person (admins: everyone's). Cheap – reads file names only. */
    public function pendingApprovals(): int
    {
        return (new \AnyMailMcp\Approvals($this->cfg->dataDir))->count($this->isAdmin() ? null : $this->userId());
    }

    public function url(string $path): string
    {
        return $this->base . $path;
    }

    public function redirect(string $path): never
    {
        Http::redirect($this->url($path));
    }

    public function isPost(): bool
    {
        return Http::method() === 'POST';
    }

    public function post(string $key): string
    {
        $v = $_POST[$key] ?? '';
        return is_string($v) ? $v : '';
    }

    /**
     * Renders templates/admin/<template>.php inside the layout. Signed-in pages get the navigation
     * and pending flash messages. Every template receives $ui (for url() and csrf()).
     */
    public function page(string $title, string $template, array $vars = [], int $status = 200): never
    {
        $nav = $flash = $me = '';
        if ($this->session->valid()) {
            $nav = View::render('admin/nav', ['ui' => $this]);
            $me = View::render('admin/me', ['ui' => $this]);
            $flash = View::render('admin/flash', ['flash' => $this->session->takeFlash()]);
            if ($this->isAdmin() && !$this->isPost()) {
                try {
                    $new = (new \AnyMailMcp\UpdateCheck($this->cfg))->available();
                    $flash = ($new !== null ? View::render('admin/update', ['ui' => $this, 'new' => $new]) : '') . $flash;
                } catch (\Throwable) {
                    // never break a page because of the update check
                }
            }
        }
        $body = $flash . View::render('admin/' . $template, $vars + ['ui' => $this]);
        Http::html(Page::render($title, $body, true, $nav, $me), $status);
    }

    public function message(string $title, string $text, int $status = 200): never
    {
        $this->page($title, 'message', ['text' => $text], $status);
    }

    /** Hidden CSRF field for forms of signed-in pages. */
    public function csrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . Http::e($this->session->csrf()) . '">';
    }
}
