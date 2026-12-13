<?php
declare(strict_types=1);

namespace AnyMailMcp;

/** Full HTML page in the shared layout (no external assets, no JavaScript). */
final class Page
{
    /**
     * @param string $body trusted HTML
     * @param string $nav  trusted HTML shown above the body (admin navigation, messages)
     */
    public static function render(string $title, string $body, bool $wide = false, string $nav = ''): string
    {
        return View::render('layout', ['title' => $title, 'body' => $body, 'wide' => $wide, 'nav' => $nav,
            'logo' => Http::basePath() . '/assets/sidefyn.png', 'help' => Http::basePath() . '/help']);
    }
}
