<?php
/** @var string $title @var string $body trusted HTML @var bool $wide @var string $nav trusted HTML @var string $me trusted HTML @var string $logo @var string $help @var Closure $e */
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
nav.top{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:-10px -8px 22px;padding:0 0 12px;border-bottom:1px solid var(--line)}
nav.top .tabs{display:flex;gap:2px;flex:1 1 auto;min-width:0;overflow-x:auto;scrollbar-width:none}
nav.top .tabs a{display:inline-flex;align-items:center;gap:7px;padding:7px 11px;border-radius:8px;color:var(--muted);text-decoration:none;font-size:14px;font-weight:500;white-space:nowrap}
nav.top .tabs a:hover{background:var(--bg);color:var(--fg)}
nav.top .tabs a.on{background:color-mix(in srgb,var(--accent) 13%,transparent);color:var(--accent);font-weight:600}
nav.top svg{width:16px;height:16px;flex:none;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
header .me{display:flex;align-items:center;gap:2px;margin-left:auto;font-weight:400;letter-spacing:0}header .me svg{width:16px;height:16px;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}header a.who{background:var(--card)}
header a.who{display:inline-flex;align-items:center;gap:7px;padding:3px 10px 3px 3px;border:1px solid var(--line);border-radius:999px;color:var(--fg);text-decoration:none;font-size:13.5px;max-width:220px}
header a.who:hover,header a.who.on{border-color:var(--accent)}
header .who-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
header .avatar{width:24px;height:24px;flex:none;border-radius:50%;background:var(--accent);color:#fff;display:inline-grid;place-items:center;font-size:12px;font-weight:700}
header .role{font-size:10.5px;font-weight:600;letter-spacing:.03em;text-transform:uppercase;color:var(--accent);background:color-mix(in srgb,var(--accent) 13%,transparent);padding:1px 6px;border-radius:999px}
header button.signout{background:none;color:var(--muted);padding:7px;border-radius:8px;display:inline-grid;place-items:center}
header button.signout:hover{background:var(--bg);color:var(--fg)}

nav.top .count-badge{background:#c77700;color:#fff;border-radius:999px;font-size:11px;font-weight:700;padding:1px 6px;margin-left:2px}
.approval{border:1px solid var(--line);border-radius:10px;padding:14px;margin:14px 0}.approval-head{display:flex;flex-wrap:wrap;gap:4px 12px;align-items:baseline;justify-content:space-between;margin-bottom:8px}
.small-alert{font-size:13.5px;padding:7px 10px;margin:6px 0}
table.mailhead th{font-size:13px;color:var(--muted);font-weight:500;width:70px;text-align:left;padding:4px 6px;vertical-align:top}table.mailhead td{font-size:14px;padding:4px 6px}
.addr{display:inline-block;margin:0 4px 2px 0}.addr.new{background:color-mix(in srgb,#c77700 14%,transparent);border-radius:6px;padding:0 6px}.addr.new i{font-style:normal;font-size:11px;font-weight:700;color:#c77700;text-transform:uppercase}
.held-messages{max-height:360px;overflow:auto;background:var(--bg);border-radius:8px;padding:6px;margin:8px 0}
pre.mail-preview.extra{max-height:160px;font-size:12.5px}.small-label{font-size:12.5px;margin-top:8px}
pre.mail-preview{white-space:pre-wrap;word-break:break-word;font:13.5px/1.5 -apple-system,system-ui,sans-serif;background:var(--bg);border-radius:8px;padding:12px;max-height:360px;overflow:auto;margin:8px 0}
@media(max-width:640px){nav.top .tabs a{padding:7px 9px}nav.top .tabs a svg{display:none}}
.alert{padding:9px 12px;border-radius:7px;margin:10px 0;border:1px solid}
.alert.ok{border-color:#2e7d32;background:rgba(46,125,50,.1)}.alert.warn{border-color:#b26a00;background:rgba(178,106,0,.1)}.alert.err{border-color:var(--danger);background:rgba(198,40,40,.1)}
code{background:var(--bg);padding:1px 5px;border-radius:4px}code.big{display:block;padding:10px;font-size:15px;word-break:break-all;user-select:all}
details{margin:8px 0}summary{cursor:pointer;color:var(--accent)}
h3{font-size:15px;margin:20px 0 6px}
.steps{display:flex;gap:6px;list-style:none;padding:0;margin:0 0 20px;font-size:13px;color:var(--muted)}
.steps li{flex:1;display:flex;align-items:center;gap:6px;padding:6px 8px;border-radius:8px;background:var(--bg)}
.steps li span{display:inline-grid;place-items:center;width:20px;height:20px;border-radius:50%;border:1.5px solid currentColor;font-size:11px;font-weight:700;flex:none}
.steps li.current{color:var(--fg);font-weight:600;background:rgba(59,186,197,.15)}.steps li.current span{background:var(--accent-strong);border-color:var(--accent-strong);color:#fff}
.steps li.done{color:var(--accent)}
.help-card{display:flex;gap:16px;align-items:center;justify-content:space-between;margin:26px 0 0;padding:14px 16px;border-radius:10px;background:rgba(59,186,197,.12);border:1px solid rgba(59,186,197,.5)}
.help-card p{margin:4px 0 0;font-size:14px}.help-card .button{flex:none;white-space:nowrap}
@media(max-width:600px){.help-card{flex-direction:column;align-items:stretch}.steps{flex-direction:column}}
.figure{margin:14px 0}.figure img{width:100%;height:auto;border-radius:12px;border:1px solid var(--line)}
.info{padding:12px 14px;border-radius:9px;background:var(--bg);margin:12px 0}.info ul,.info ol{margin:6px 0 0;padding-left:20px}
ol.guide li,ul.examples li{margin:6px 0}ul.examples li{font-style:italic}
.client{border:1px solid var(--line);border-radius:10px;padding:0 14px;margin:10px 0}.client[open]{padding-bottom:10px}
.client>summary{padding:12px 0;font-weight:700;color:var(--fg);font-size:15px}.client>summary .muted{font-weight:400}
ol.guide code.big{margin:6px 0}
.section-head{display:flex;align-items:center;justify-content:space-between;gap:10px}.section-head h2{margin-bottom:4px}
.count{display:inline-grid;place-items:center;min-width:22px;height:22px;padding:0 6px;border-radius:11px;background:var(--bg);font-size:12px;vertical-align:middle}
button.small{padding:5px 10px;font-size:13px}.inline-actions{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0 6px}
.mailboxes{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px;margin:12px 0 8px}
.mailbox{border:1px solid var(--line);border-radius:10px;padding:12px 14px;font-size:14px;min-width:0}
.mb-head{display:flex;align-items:center;gap:8px}.mb-email{font-weight:700;overflow-wrap:anywhere;color:var(--fg);min-width:0}
.dot{width:10px;height:10px;border-radius:50%;flex:none}.dot.ok{background:#2e7d32}.dot.bad{background:var(--danger)}.dot.unknown{background:var(--line)}
.badge{margin-left:auto;font-size:12px;padding:1px 7px;border-radius:9px;background:rgba(59,186,197,.18);white-space:nowrap}
.mb-meta{font-size:12.5px;margin:8px 0;line-height:1.5}.mb-links{display:flex;gap:12px;font-size:13px}.mb-links.tabs{font-size:14px;margin:0 0 16px;padding-bottom:10px;border-bottom:1px solid var(--line)}
.mailbox.add{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;border-style:dashed;color:var(--accent);text-decoration:none;min-height:120px}
.mailbox.add span{font-size:26px;line-height:1}
.err-text{color:var(--danger);font-size:13px;margin-top:4px}
.tiles{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:14px 0 20px}
.tile{border:1px solid var(--line);border-radius:10px;padding:12px}.tile b{display:block;font-size:24px;font-variant-numeric:tabular-nums}.tile b small{font-size:14px;color:var(--muted);font-weight:400}
.tile span{color:var(--muted);font-size:13px}.tile.warn b{color:var(--danger)}
svg.chart{width:100%;height:auto;display:block;margin:6px 0}svg.chart .bar{fill:var(--accent)}svg.chart .hit{fill:transparent}svg.chart .col:hover .bar{fill:var(--accent-strong);opacity:.8}
svg.chart .col:hover .hit{fill:var(--line);opacity:.35}svg.chart .grid{stroke:var(--line);stroke-dasharray:2 3}svg.chart .base{stroke:var(--muted);stroke-width:1}
svg.chart .axis{fill:var(--muted);font-size:11px}
table.stats td,table.stats th,table.log th{font-size:13.5px;text-align:left;padding:7px 6px}table.stats th.num,table.stats td.num,table.log th.num,th.num,td.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.tiles+.info{margin-top:0}table.stats.narrow{max-width:460px}@media(max-width:560px){.tiles{grid-template-columns:repeat(2,1fr)}}
.meter{height:4px;background:var(--line);border-radius:2px;margin-top:5px;max-width:240px}.meter i{display:block;height:4px;background:var(--accent);border-radius:2px}
details.small-details summary{font-size:13px;color:var(--muted);cursor:pointer}
table.log td{font-size:13.5px}.nowrap{white-space:nowrap}tr.failed td{background:rgba(198,40,40,.05)}b.strong{color:var(--danger)}
.filters{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:10px 0}.filters select{width:auto;margin:0}.filters label.check{margin:0}
textarea{width:100%;min-height:120px;font:13px/1.45 ui-monospace,Menlo,monospace;padding:9px;border:1px solid var(--line);border-radius:7px;background:var(--card);color:var(--fg);box-sizing:border-box}
.sig-preview{border:1px solid var(--line);border-radius:9px;padding:14px;background:#fff;color:#222;font:14px/1.45 Arial,sans-serif;overflow:auto}
.sig-preview td,.sig-preview th{border:0;background:none}
[hidden]{display:none!important}
.variant{margin:14px 0}.variant-head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;margin-bottom:6px}
.variant-actions{display:flex;gap:6px;align-items:center}.variant-actions form{margin:0}
button.small,a.button.small{padding:5px 11px;font-size:13px;font-weight:500}.danger-text{color:var(--danger)!important}
.undo-bar{display:flex;align-items:center;gap:10px;justify-content:space-between}
.sig-toolbar{display:flex;flex-wrap:wrap;gap:6px;padding:6px;border:1px solid var(--line);border-bottom:0;border-radius:9px 9px 0 0;background:var(--bg)}
.sig-group{display:inline-flex;gap:2px;padding-right:6px;border-right:1px solid var(--line)}.sig-group:last-child{border:0;margin-left:auto}
.sig-toolbar button{background:transparent;color:var(--fg);border:1px solid transparent;padding:4px 9px;font-weight:500;font-size:13.5px;border-radius:6px;min-width:30px}
.sig-toolbar button:hover{border-color:var(--line);background:var(--card)}.sig-toolbar button.on{background:var(--card);border-color:var(--accent);color:var(--accent)}
.sig-toolbar button:disabled{opacity:.35;cursor:default}
.sig-color{position:relative;display:inline-flex;align-items:center;justify-content:center;width:30px;cursor:pointer;margin:0;font-weight:700;text-decoration:underline;text-decoration-color:#1a73e8;text-decoration-thickness:3px}
.sig-color input{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%;padding:0;border:0}
.sig-linkbar{display:flex;flex-wrap:wrap;gap:6px;padding:6px;border:1px solid var(--line);border-bottom:0;background:var(--bg)}.sig-linkbar input{flex:1;min-width:220px;margin:0}
.sig-editor{min-height:180px;border-radius:0 0 9px 9px;outline:none}.sig-editor:focus{box-shadow:0 0 0 2px color-mix(in srgb,var(--accent) 40%,transparent)}
.sig-editor img{cursor:default}
textarea.sig-html{font:12.5px/1.45 ui-monospace,Menlo,monospace}.sig-toolbar:not([hidden])~textarea.sig-html{border-radius:0 0 9px 9px;margin-top:0}
.hint{font-size:13px;color:var(--muted);margin:4px 0 0}
footer{max-width:560px;margin:18px auto 6vh;text-align:center;font-size:12px;color:var(--muted)}.wide footer{max-width:760px}
footer a.by{display:inline-flex;align-items:center;gap:6px;color:var(--muted);text-decoration:none}
footer img{height:16px;width:auto;display:block}
</style>
</head>
<body<?= $wide ? ' class="wide"' : '' ?>>
<header class="brand"><span class="dot"></span>any-mail-mcp<?= $me ?? '' ?></header>
<main>
<?= $nav ?>
<h1><?= $e($title) ?></h1>
<?= $body ?>
</main>
<footer>
  <a class="by" href="https://sidefyn.ch/?ref=any-mail-mcp" target="_blank" rel="noopener">open source by <picture><source srcset="<?= $e(str_replace('.png', '-dark.png', $logo)) ?>" media="(prefers-color-scheme: dark)"><img src="<?= $e($logo) ?>" alt="sidefyn" width="44" height="16"></picture></a>
  · <a href="<?= $e($help) ?>">Guide &amp; help</a><?php if (($version ?? null) !== null): ?> · <a href="<?= $e($help) ?>#updates">v<?= $e($version) ?></a><?php endif ?>
</footer>
</body>
</html>
