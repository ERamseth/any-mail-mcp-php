<?php
declare(strict_types=1);

namespace AnyMailMcp;

/** Minimal HTML layout for the login, setup and admin pages (no external assets, no JavaScript). */
final class Page
{
    public static function render(string $title, string $body, bool $wide = false): string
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
            . 'main.wide{max-width:760px;margin-top:4vh}h2{font-size:16px;margin:26px 0 8px}'
            . 'table{width:100%;border-collapse:collapse;margin:8px 0}td{padding:7px 6px;border-top:1px solid var(--line);vertical-align:top}'
            . 'select{padding:8px;border:1px solid var(--line);border-radius:7px;background:var(--card);color:inherit;font:inherit;width:100%}'
            . 'fieldset{border:1px solid var(--line);border-radius:9px;margin:18px 0 0;padding:4px 14px 14px}legend{font-weight:600;padding:0 6px}'
            . '.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:0 12px}'
            . 'label.check{font-weight:400;display:flex;gap:8px;align-items:baseline}label.check input{width:auto}'
            . 'a.button{display:inline-block;padding:9px 16px;border-radius:7px;background:var(--accent);color:#fff;text-decoration:none;font-weight:600}'
            . 'a.button.secondary{background:transparent;color:var(--fg);border:1px solid var(--line)}'
            . 'button.danger{background:#c62828}form.danger{margin-top:28px;padding-top:14px;border-top:1px solid var(--line)}'
            . 'button.link{background:none;color:var(--accent);padding:0;font-weight:400}form.inline{display:inline-flex;gap:8px;margin:0}'
            . 'nav{display:flex;gap:16px;align-items:center;margin:-8px 0 18px;padding-bottom:10px;border-bottom:1px solid var(--line)}nav form{margin-left:auto}'
            . '.alert{padding:9px 12px;border-radius:7px;margin:10px 0;border:1px solid}.alert.ok{border-color:#2e7d32;background:rgba(46,125,50,.1)}'
            . '.alert.warn{border-color:#b26a00;background:rgba(178,106,0,.1)}.alert.err{border-color:#c62828;background:rgba(198,40,40,.1)}'
            . 'code.big{display:block;padding:10px;font-size:15px;word-break:break-all;user-select:all}details{margin:8px 0}summary{cursor:pointer;color:var(--accent)}'
            . 'footer{text-align:center;font-size:12px;color:var(--muted);margin:-4vh 0 4vh}'
            . '</style></head><body><main' . ($wide ? ' class="wide"' : '') . '><h1>' . Http::e($title) . '</h1>' . $body . '</main>'
            . '<footer>any-mail-mcp-php</footer></body></html>';
    }
}
