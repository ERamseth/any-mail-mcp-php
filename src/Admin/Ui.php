<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Config;
use AnyMailMcp\Http;
use AnyMailMcp\OAuth;
use AnyMailMcp\Page;
use AnyMailMcp\View;

/** What every admin page needs: config, session, URLs and page rendering. */
final class Ui
{
    public function __construct(
        public readonly Config $cfg,
        public readonly OAuth $oauth,
        public readonly Session $session,
        public readonly string $base,
    ) {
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
        $nav = '';
        if ($this->session->valid()) {
            $nav = View::render('admin/nav', ['ui' => $this, 'flash' => $this->session->takeFlash()]);
        }
        $body = View::render('admin/' . $template, $vars + ['ui' => $this]);
        Http::html(Page::render($title, $body, $nav !== '', $nav), $status);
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
