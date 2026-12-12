<?php
declare(strict_types=1);

namespace AnyMailMcp;

/** Minimal HTML layout for the login, setup and admin pages (no external assets, no JavaScript). */
final class Page
{
    public static function render(string $title, string $body): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . Http::e($title) . ' – any-mail-mcp</title><style>'
            . ':root{color-scheme:light dark;--fg:#1d2733;--muted:#667;--bg:#f5f7f9;--card:#fff;--line:#dde3e8;--accent:#1f6feb}'
            . '@media(prefers-color-scheme:dark){:root{--fg:#e6edf3;--muted:#9aa5b1;--bg:#0d1117;--card:#161b22;--line:#30363d;--accent:#4c8dff}}'
            . 'body{margin:0;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--fg)}'
            . 'main{max-width:560px;margin:8vh auto;padding:28px;background:var(--card);border:1px solid var(--line);border-radius:12px}'
            . 'h1{font-size:20px;margin:0 0 16px}.muted{color:var(--muted);font-size:13px}'
            . 'label{display:block;margin:14px 0 4px;font-weight:600}'
            . 'input{width:100%;box-sizing:border-box;padding:9px 11px;border:1px solid var(--line);border-radius:7px;background:transparent;color:inherit;font:inherit}'
            . '.row{display:flex;gap:10px;margin-top:18px}'
            . 'button{padding:9px 16px;border:0;border-radius:7px;background:var(--accent);color:#fff;font:inherit;font-weight:600;cursor:pointer}'
            . 'button.secondary{background:transparent;color:var(--fg);border:1px solid var(--line)}'
            . 'code{background:var(--bg);padding:1px 5px;border-radius:4px}a{color:var(--accent)}'
            . 'footer{text-align:center;font-size:12px;color:var(--muted);margin:-4vh 0 4vh}'
            . '</style></head><body><main><h1>' . Http::e($title) . '</h1>' . $body . '</main>'
            . '<footer>any-mail-mcp-php</footer></body></html>';
    }
}
