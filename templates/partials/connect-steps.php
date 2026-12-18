<?php /** @var string $base @var list<string> $hosts hosts that apps may sign in from @var Closure $e */
$mcpUrl = $base . '/mcp';
// Out of the box only Claude's own hosts may sign in. Other apps say so until an admin allows their host.
$locked = function (string $app, array $needs) use ($hosts, $e): string {
    if (array_diff($needs, $hosts) === []) {
        return '';
    }
    return '<div class="alert warn"><b>Not allowed yet.</b> This installation only lets Claude on the web, in the desktop app and on the phone sign in. To allow '
        . $e($app) . ', an admin runs this in the app folder on the server: <code>php bin/amm set oauth_redirect_hosts \''
        . $e((string) json_encode(array_values(array_unique(array_merge($hosts, $needs))))) . '\'</code></div>';
};
?>
<p class="muted">Pick the app you use. Menu names were checked in December 2026; if they differ slightly in your version, look for "Connectors" or "custom MCP server".</p>

<details class="client" open>
  <summary>Claude <span class="muted">– claude.ai, desktop app and phone</span></summary>
  <figure class="figure"><img src="<?= $e($base) ?>/assets/connect-claude.svg" alt="Claude: Customize, Connectors, + Add, Add custom connector, paste the URL; then sign in on this site and allow access." width="720" height="300"></figure>
  <ol class="guide">
    <li>Open <a href="https://claude.ai" target="_blank" rel="noopener">claude.ai</a> or the Claude desktop app.</li>
    <li>Click <b>Customize</b> → <b>Connectors</b> → <b>+ Add</b> → <b>Add custom connector</b>.</li>
    <li>Paste this URL: <code class="big"><?= $e($mcpUrl) ?></code> Name: <code>Mail</code>. Click <b>Add</b>.</li>
    <li>Click <b>Connect</b> (or "Sign in"). A page of this site opens: sign in with <b>your e-mail and password</b> → <b>Allow access</b>.</li>
    <li>Done. The connector works on the web, in the desktop app and on your phone. In a chat, "Mail" must be switched on in the <b>+</b> menu under connectors.</li>
  </ol>
  <p class="muted">Free plans can add one custom connector. Team and Enterprise: an owner adds the connector for the organization first; then everyone clicks Connect in Customize → Connectors.
  <a href="https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp" target="_blank" rel="noopener">Claude help article</a></p>
</details>

<details class="client">
  <summary>ChatGPT <span class="muted">– on the web</span></summary>
  <?= $locked('ChatGPT', ['chatgpt.com']) ?>
  <p class="muted">If you don't see "Add custom MCP server", switch on <b>Developer mode</b> first: Settings → Apps → Advanced settings. In company workspaces an admin may have to allow it.</p>
  <figure class="figure"><img src="<?= $e($base) ?>/assets/connect-chatgpt.svg" alt="ChatGPT: Plugins, plus, Add custom MCP server, URL and OAuth, then install and sign in on this site." width="720" height="300"></figure>
  <ol class="guide">
    <li>Open <a href="https://chatgpt.com" target="_blank" rel="noopener">chatgpt.com</a> → <b>Plugins</b> → <b>+</b> → <b>Add custom MCP server</b>.</li>
    <li>Name: <code>Mail</code>. URL: <code class="big"><?= $e($mcpUrl) ?></code></li>
    <li>Authentication: <b>OAuth</b>. Tick <b>I understand and want to continue</b> → <b>Create as a plugin</b>.</li>
    <li><b>Install</b> the new plugin. A page of this site opens: sign in with <b>your e-mail and password</b> → <b>Allow access</b>.</li>
    <li>In a new chat type <b>@</b> and choose <b>Mail</b>.</li>
  </ol>
  <p class="muted"><a href="https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt" target="_blank" rel="noopener">OpenAI help article</a></p>
</details>

<details class="client">
  <summary>Claude Code <span class="muted">– terminal</span></summary>
  <?= $locked('Claude Code', ['localhost', '127.0.0.1']) ?>
  <ol class="guide">
    <li>Run: <code class="big">claude mcp add --transport http mail <?= $e($mcpUrl) ?></code></li>
    <li>Start Claude Code, type <code>/mcp</code>, choose <b>mail</b> → <b>Authenticate</b>, then sign in with your e-mail and password in the browser.</li>
  </ol>
</details>

<details class="client">
  <summary>Other apps and automations <span class="muted">– n8n, scripts</span></summary>
  <p>Create an access token under <a href="<?= $e($base) ?>/admin/connections">Connections</a> and send it as header
  <code>Authorization: Bearer &lt;token&gt;</code> to <code><?= $e($mcpUrl) ?></code>.</p>
</details>

<h3>Try it</h3>
<ul class="examples">
  <li>"What are my unread e-mails from today? Summarize them."</li>
  <li>"Which customer enquiries in info@ and support@ from this week have not been answered yet?"</li>
  <li>"Draft a friendly reply to the latest e-mail from Anna – don't send it."</li>
</ul>
<p class="muted">Drafts appear in your Drafts folder, so you can check them in your normal mail app before sending.</p>
