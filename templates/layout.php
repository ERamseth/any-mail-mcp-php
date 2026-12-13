<?php
/** @var string $title @var string $body trusted HTML @var bool $wide @var string $nav trusted HTML @var string $logo @var Closure $e */
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $e($title) ?> – any-mail-mcp</title>
<style>
:root{color-scheme:light dark;--fg:#294053;--muted:#6b7a88;--bg:#f3f6f8;--card:#fff;--line:#dde4ea;--accent:#1f9aa5;--accent-strong:#3bbac5;--danger:#c62828}
@media(prefers-color-scheme:dark){:root{--fg:#e6edf3;--muted:#9aa8b5;--bg:#0f1720;--card:#17212c;--line:#2c3a48;--accent:#3bbac5;--accent-strong:#3bbac5}}
body{margin:0;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--fg)}
header.brand{max-width:560px;margin:6vh auto 12px;padding:0 4px;display:flex;align-items:center;gap:8px;font-weight:700;letter-spacing:.2px}
header.brand .dot{width:10px;height:10px;border-radius:50%;background:var(--accent-strong)}
main{max-width:560px;margin:0 auto;padding:28px;background:var(--card);border:1px solid var(--line);border-radius:12px;border-top:3px solid var(--accent-strong)}
.wide header.brand,.wide main{max-width:760px}
h1{font-size:20px;margin:0 0 16px}h2{font-size:16px;margin:26px 0 8px}
.muted{color:var(--muted);font-size:13px}a{color:var(--accent)}
label{display:block;margin:14px 0 4px;font-weight:600}
input,select{width:100%;box-sizing:border-box;padding:9px 11px;border:1px solid var(--line);border-radius:7px;background:var(--card);color:inherit;font:inherit}
input:focus,select:focus{outline:2px solid var(--accent-strong);outline-offset:-1px}
label.check{font-weight:400;display:flex;gap:8px;align-items:baseline}label.check input{width:auto}
fieldset{border:1px solid var(--line);border-radius:9px;margin:18px 0 0;padding:4px 14px 14px}legend{font-weight:600;padding:0 6px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:0 12px}
.row{display:flex;flex-wrap:wrap;gap:10px;margin-top:18px}
button,a.button{display:inline-block;padding:9px 16px;border:0;border-radius:7px;background:var(--accent);color:#fff;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
button.secondary,a.button.secondary{background:transparent;color:var(--fg);border:1px solid var(--line)}
button.danger{background:var(--danger)}button.link{background:none;color:var(--accent);padding:0;font-weight:400}
form.inline{display:inline-flex;gap:8px;margin:0}form.danger{margin-top:28px;padding-top:14px;border-top:1px solid var(--line)}
table{width:100%;border-collapse:collapse;margin:8px 0}td{padding:7px 6px;border-top:1px solid var(--line);vertical-align:top}
nav{display:flex;gap:16px;align-items:center;margin:-8px 0 18px;padding-bottom:10px;border-bottom:1px solid var(--line)}nav form{margin-left:auto}
.alert{padding:9px 12px;border-radius:7px;margin:10px 0;border:1px solid}
.alert.ok{border-color:#2e7d32;background:rgba(46,125,50,.1)}.alert.warn{border-color:#b26a00;background:rgba(178,106,0,.1)}.alert.err{border-color:var(--danger);background:rgba(198,40,40,.1)}
code{background:var(--bg);padding:1px 5px;border-radius:4px}code.big{display:block;padding:10px;font-size:15px;word-break:break-all;user-select:all}
details{margin:8px 0}summary{cursor:pointer;color:var(--accent)}
footer{max-width:560px;margin:18px auto 6vh;text-align:center;font-size:12px;color:var(--muted)}.wide footer{max-width:760px}
footer a.by{display:inline-flex;align-items:center;gap:6px;color:var(--muted);text-decoration:none}
footer img{height:16px;background:#fff;border-radius:4px;padding:2px 5px}
</style>
</head>
<body<?= $wide ? ' class="wide"' : '' ?>>
<header class="brand"><span class="dot"></span>any-mail-mcp</header>
<main>
<h1><?= $e($title) ?></h1>
<?= $nav ?>
<?= $body ?>
</main>
<footer>
  <a class="by" href="https://sidefyn.ch/?ref=any-mail-mcp" target="_blank" rel="noopener">open source by <img src="<?= $e($logo) ?>" alt="sidefyn" width="44" height="16"></a>
  · <a href="mailto:info@sidefyn.ch?subject=any-mail-mcp">help with setup</a>
</footer>
</body>
</html>
