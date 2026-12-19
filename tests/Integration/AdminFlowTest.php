<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\FileStore;
use PHPUnit\Framework\TestCase;

/** Setup wizard and admin area in the browser flow a new user goes through, against `php -S` + GreenMail. */
final class AdminFlowTest extends TestCase
{
    private const PASSWORD = 'a long admin password';
    private const ME = ['name' => 'Owner', 'login' => 'owner@example.test'];

    private LocalServer $server;
    private string $dataDir;

    protected function setUp(): void
    {
        TestEnv::skipUnlessAvailable($this);
        $this->dataDir = TestEnv::dataDir();
        $this->server = new LocalServer($this->dataDir);
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop();
            TestEnv::rmrf($this->dataDir);
        }
    }

    private function http(string $method, string $path, ?array $form = null): array
    {
        return $this->server->request($method, $path, $form);
    }

    private static function csrf(string $html): string
    {
        preg_match('~name="csrf" value="([a-f0-9]+)"~', $html, $m);
        return $m[1] ?? '';
    }

    private function config(): string
    {
        return (string) file_get_contents($this->dataDir . '/config.php');
    }

    public function testNewUserJourney(): void
    {
        // A fresh installation sends everything to the setup.
        $this->assertSame([302, $this->server->base . '/setup'], array_slice($this->redirect('GET', '/'), 0, 2));
        $this->assertSame(302, $this->http('GET', '/admin')[0]);

        [$st, , $html] = $this->http('GET', '/help');
        $this->assertSame(200, $st, 'the guide is public, also before setup');
        $this->assertStringContainsString('Connect Claude', $html);
        $this->assertStringContainsString('app password', $html);
        $this->assertStringNotContainsString('This installation:', $html, 'the version is only shown to signed-in admins');

        [$st, , $html] = $this->http('GET', '/setup');
        $this->assertSame(200, $st);
        $this->assertStringContainsString('how-it-works.svg', $html);
        $this->assertStringContainsString('Server check', $html);
        $this->assertStringContainsString('sidefyn', $html);

        // Each setup response carries a fresh form token (as a browser would submit it).
        [, , $html] = $this->http('POST', '/setup', self::ME + ['csrf' => 'wrong', 'password' => self::PASSWORD, 'password2' => self::PASSWORD]);
        $this->assertStringContainsString('expired', $html);
        [, , $html] = $this->http('POST', '/setup', self::ME + ['csrf' => self::csrf($html), 'password' => 'short', 'password2' => 'short']);
        $this->assertStringContainsString('12 characters', $html);
        [$st, $h] = $this->http('POST', '/setup', self::ME + ['csrf' => self::csrf($html), 'password' => self::PASSWORD, 'password2' => self::PASSWORD]);
        $this->assertSame(302, $st);
        $this->assertStringEndsWith('/admin/account', $h['location']);
        $this->assertSame(302, $this->http('GET', '/setup')[0], 'setup is closed once installed');

        // Add a mailbox: autodetection finds nothing for example.test, so the settings are typed in.
        [, , $html] = $this->http('GET', '/admin/account');
        $csrf = self::csrf($html);
        $this->assertNotSame('', $csrf);
        [$st, , $html] = $this->http('POST', '/admin/account', ['csrf' => $csrf, 'action' => 'detect',
            'email' => 'alice@example.test', 'password' => 'secret', 'name' => 'Alice', 'language' => 'de']);
        $this->assertSame(200, $st);
        $this->assertStringContainsString('No settings found', $html);
        $this->assertStringNotContainsString('enc:v1', $html, 'passwords never go back to the browser');

        // The new mailbox is pre-ticked for the admin who adds it.
        $this->assertSame(1, preg_match('~name="access\[([a-z0-9]+)\]" value="1" checked~', $html, $m), 'admin pre-selected');
        $me = $m[1];
        // What a new mailbox starts with: nothing allowed, text only, 20 e-mails an hour, nobody trusted.
        $this->assertSame(0, preg_match('~name="permissions\[[a-z]+\]" value="1" checked~', $html));
        $this->assertStringContainsString('name="plain_text" value="1" checked', $html);
        $this->assertStringContainsString('name="safety[approval]" value="new" checked', $html);
        $this->assertStringContainsString('name="safety[max_per_hour]" value="20"', $html);
        $this->assertStringContainsString('name="safety[max_bulk]" value="50"', $html);
        $this->assertMatchesRegularExpression('~<textarea id="trusted"[^>]*></textarea>~', $html);
        $form = fn (int $smtpPort) => ['csrf' => $csrf, 'action' => 'save', 'name' => 'Alice', 'language' => 'de', 'access' => [$me => '1'],
            'imap' => ['host' => TestEnv::HOST, 'port' => 3993, 'encryption' => 'ssl', 'username' => 'alice@example.test', 'skip_cert' => '1'],
            'smtp' => ['host' => TestEnv::HOST, 'port' => $smtpPort, 'encryption' => 'ssl', 'username' => 'alice@example.test', 'skip_cert' => '1', 'same_password' => '1'],
            'permissions' => ['send' => '1']];
        [$st, , $html] = $this->http('POST', '/admin/account', $form(3999));
        $this->assertSame(400, $st);
        $this->assertStringContainsString('connection test failed', $html);
        $this->assertStringContainsString('IMAP: signed in', $html);

        // Second attempt without retyping the password: the draft in the session still has it.
        [$st, $h] = $this->http('POST', '/admin/account', $form(3465));
        $this->assertSame(302, $st, 'saved after a successful test');
        $this->assertStringContainsString('email=alice%40example.test', $h['location']);
        $this->assertStringContainsString('enc:v1:', $this->config());
        $this->assertStringNotContainsString("'secret'", $this->config());

        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('>v' . \AnyMailMcp\McpServer::VERSION . '</a>', $html, 'version in the footer');
        [, , $help] = $this->http('GET', '/help');
        $this->assertStringContainsString('This installation: <b>' . \AnyMailMcp\McpServer::VERSION, $help);
        $this->assertStringContainsString('Checking for new versions is off', $help, 'switched off for the test suite');
        $this->assertStringContainsString('alice@example.test', $html);
        $this->assertStringContainsString('Last step: connect Claude', $html, 'onboarding until an app is connected');
        $this->assertStringContainsString('/mcp', $html);
        $this->assertStringContainsString('Used by: Owner', $html);
        $this->assertStringContainsString('Add another mailbox', $html);
        $this->assertStringContainsString('dot ok', $html, 'status checked after saving');
        $this->assertMatchesRegularExpression('~\d+ unread~', $html);

        // Instructions by e-mail: off until an address is set; complete settings only; the phrase never goes back to the browser.
        $edit = '/admin/account?email=alice%40example.test';
        [, , $html] = $this->http('GET', $edit);
        $this->assertStringContainsString('Instructions by e-mail', $html);
        $this->assertStringContainsString('name="agent[address]" value=""', $html);
        $agent = ['address' => 'alice-orders@example.test', 'instructors' => "bob@example.test\n@other.test", 'copies' => 'bob@example.test', 'phrase' => 'Blue Heron 42'];
        [$st, , $html] = $this->http('POST', $edit, $form(3465) + ['plain_text' => '1', 'agent' => $agent]);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('Not usable as instructors (full addresses only, not the mailbox&#039;s own): @other.test', $html);
        $this->assertStringContainsString('need your mail server&#039;s name', $html);
        $this->assertStringNotContainsString('Blue Heron', $html);
        $agent['instructors'] = 'bob@example.test';
        [$st] = $this->http('POST', $edit, $form(3465) + ['plain_text' => '1', 'safety' => ['auth_server' => 'mx.example.test'], 'agent' => $agent]);
        $this->assertSame(302, $st);
        $this->assertStringNotContainsString('Blue Heron', $this->config(), 'stored encrypted');
        [, , $html] = $this->http('GET', $edit);
        $this->assertStringContainsString('name="agent[address]" value="alice-orders@example.test"', $html);
        $this->assertStringContainsString('saved; leave empty to keep it', $html);
        $this->assertStringNotContainsString('Blue Heron', $html);
        // Saving again without typing the phrase keeps it; an empty address switches the channel off.
        unset($agent['phrase']);
        [$st] = $this->http('POST', $edit, $form(3465) + ['plain_text' => '1', 'safety' => ['auth_server' => 'mx.example.test'], 'agent' => $agent]);
        $this->assertSame(302, $st);
        putenv('ANY_MAIL_MCP_DATA=' . $this->dataDir); // read what the server saved
        $cfg = \AnyMailMcp\Config::load(dirname(__DIR__, 2));
        $acc = \AnyMailMcp\Account::withSecrets($cfg->account('alice@example.test'), new \AnyMailMcp\Crypto($this->dataDir));
        $this->assertSame(['Blue Heron 42', ['bob@example.test']], [$acc['agent']['phrase'], $acc['agent']['copies']]);
        $this->assertTrue(\AnyMailMcp\Mail\Instructions::active($acc));
        // A phrase that is too short is refused, and not kept in the form for the next click either.
        $saved = fn () => \AnyMailMcp\Account::withSecrets(\AnyMailMcp\Config::load(dirname(__DIR__, 2))->account('alice@example.test'),
            new \AnyMailMcp\Crypto($this->dataDir))['agent']['phrase'];
        $channel = ['plain_text' => '1', 'safety' => ['auth_server' => 'mx.example.test']];
        [$st, , $html] = $this->http('POST', $edit, $form(3465) + $channel + ['agent' => ['phrase' => 'abc'] + $agent]);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('at least 8 characters', $html);
        [$st] = $this->http('POST', $edit, $form(3465) + $channel + ['agent' => $agent]);
        $this->assertSame(302, $st);
        $this->assertSame('Blue Heron 42', $saved());
        [$st] = $this->http('POST', $edit, ['action' => 'find_server'] + $form(3465) + $channel + ['agent' => ['phrase' => 'abc'] + $agent]);
        $this->assertSame(200, $st);
        [$st] = $this->http('POST', $edit, $form(3465) + $channel + ['agent' => $agent]);
        $this->assertSame(302, $st);
        $this->assertSame('Blue Heron 42', $saved(), 'typed before "Find it", then saved with the field empty');
        // "Act on instructions only": off unless ticked, kept when ticked.
        $instructedOnly = fn () => \AnyMailMcp\Mail\Instructions::instructedOnly(\AnyMailMcp\Config::load(dirname(__DIR__, 2))->account('alice@example.test'));
        $this->assertFalse($instructedOnly());
        [$st] = $this->http('POST', $edit, $form(3465) + $channel + ['agent' => ['instructed_only' => '1'] + $agent]);
        $this->assertSame(302, $st);
        $this->assertTrue($instructedOnly());
        [, , $html] = $this->http('GET', $edit);
        $this->assertStringContainsString('name="agent[instructed_only]" value="1" checked', $html);
        [$st] = $this->http('POST', $edit, $form(3465) + $channel + ['agent' => $agent]);
        $this->assertFalse($instructedOnly(), 'unticked');
        [$st] = $this->http('POST', $edit, $form(3465) + ['plain_text' => '1', 'safety' => ['auth_server' => 'mx.example.test'], 'agent' => ['address' => ''] + $agent]);
        $this->assertSame(302, $st);
        $this->assertFalse(\AnyMailMcp\Mail\Instructions::active(\AnyMailMcp\Config::load(dirname(__DIR__, 2))->account('alice@example.test')));

        // Signature editor: text plus a logo builds an HTML signature that uses cid:logo.
        $png = sys_get_temp_dir() . '/amm-logo-' . bin2hex(random_bytes(3)) . '.png';
        $img = imagecreatetruecolor(60, 20);
        imagepng($img, $png);
        [$st, $h] = $this->server->upload('/admin/signature?email=alice%40example.test',
            ['csrf' => $csrf, 'text' => "Alice\nExample Ltd", 'html' => '', 'images_mode' => 'link'], ['logo' => $png]);
        @unlink($png);
        $this->assertSame(302, $st);
        [, , $html] = $this->http('GET', '/admin/signature?email=alice%40example.test');
        $this->assertStringContainsString('Signature saved', $html);
        $this->assertStringContainsString('Example Ltd', $html);
        $this->assertMatchesRegularExpression('~/signature-assets/alice-example-test-logo-[a-f0-9]{8}\.png~', $html, 'preview shows the uploaded logo');
        $this->assertStringContainsString('cid:logo', $this->config());

        // Variants: add, edit, delete and undo – each from its own card.
        $sig = '/admin/signature?email=alice%40example.test';
        [$st, , $html] = $this->http('GET', $sig . '&edit=new');
        $this->assertSame(200, $st);
        $this->assertStringContainsString('sig-editor.js', $html);
        preg_match('~/signature-assets/[^"?]+\?v=[0-9a-f]+~', $html, $logo);
        $this->http('POST', $sig, ['csrf' => $csrf, 'action' => 'variant_save', 'index' => 'new', 'text_mode' => 'auto',
            'html' => '<b>Alice</b> · <a href="https://example.com/b">Project B</a><img src="https://mail.example.test' . $logo[0] . '"><script>x()</script>']);
        [, , $html] = $this->http('GET', $sig);
        $this->assertStringContainsString('2 variants', $html);
        $this->assertStringContainsString('Project B', $html);
        $this->assertStringNotContainsString('x()', $this->config(), 'scripts are removed');
        $this->assertStringNotContainsString('?v=', $this->config(), 'logo URL from the editor is stored as cid:logo');
        $this->assertGreaterThanOrEqual(2, substr_count($this->config(), 'cid:logo'));
        $this->http('POST', $sig, ['csrf' => $csrf, 'action' => 'variant_save', 'index' => '1', 'text_mode' => 'auto', 'html' => '<b>Alice</b> · Project C']);
        [, , $html] = $this->http('GET', $sig);
        $this->assertStringContainsString('Project C', $html);
        $this->assertStringNotContainsString('Project B', $html);
        $this->http('POST', $sig, ['csrf' => $csrf, 'action' => 'variant_delete', 'index' => '1']);
        [, , $html] = $this->http('GET', $sig);
        $this->assertStringNotContainsString('Project C', $html);
        $this->assertStringContainsString('variant_undo', $html);
        $this->http('POST', $sig, ['csrf' => $csrf, 'action' => 'variant_undo']);
        [, , $html] = $this->http('GET', $sig);
        $this->assertStringContainsString('Project C', $html);
        $this->assertStringContainsString('2 variants', $html);

        [$st, , $html] = $this->http('GET', '/admin/activity');
        $this->assertSame(200, $st);
        $this->assertStringContainsString('Nothing yet', $html);

        // Every signed-in POST needs the CSRF token.
        $this->assertSame(400, $this->http('POST', '/admin/account?email=alice%40example.test', ['action' => 'remove'])[0]);

        // Access token is shown once and stored hashed.
        [, , $html] = $this->http('POST', '/admin/connections', ['csrf' => $csrf, 'action' => 'create_token', 'name' => 'n8n']);
        $this->assertMatchesRegularExpression('~amm_[a-f0-9]{48}~', $html);
        preg_match('~amm_[a-f0-9]{48}~', $html, $m);
        $this->assertStringContainsString(hash('sha256', $m[0]), $this->config());

        // Manual OAuth setup (hoster firewall blocks ChatGPT's automatic registration).
        [, , $html] = $this->http('POST', '/admin/connections', ['csrf' => $csrf, 'action' => 'manual_client', 'callback' => 'https://evil.example/cb']);
        $this->assertStringContainsString('Allowed hosts', $html);
        // A fresh installation lets only Claude sign in. The Guide tells an admin how to allow another app.
        $cb = 'https://chatgpt.com/connector/oauth/abc123';
        $html = $this->http('POST', '/admin/connections', ['csrf' => $csrf, 'action' => 'manual_client', 'callback' => $cb])[2];
        $this->assertStringContainsString('Allowed hosts: claude.ai, claude.com.', $html);
        $guide = $this->http('GET', '/help')[2];
        $this->assertStringContainsString('php bin/amm set oauth_redirect_hosts \'[&quot;claude.ai&quot;,&quot;claude.com&quot;,&quot;chatgpt.com&quot;]\'', $guide);
        $this->assertStringContainsString('To allow Claude Code', $guide);
        putenv('ANY_MAIL_MCP_DATA=' . $this->dataDir);
        $cfg = \AnyMailMcp\Config::load(dirname(__DIR__, 2));
        $cfg->set('oauth_redirect_hosts', ['claude.ai', 'claude.com', 'chatgpt.com']);
        $cfg->save();
        $guide = $this->http('GET', '/help')[2];
        $this->assertStringNotContainsString('To allow ChatGPT', $guide);
        $this->assertStringContainsString('To allow Claude Code', $guide);
        [$st, , $html] = $this->http('POST', '/admin/connections', ['csrf' => $csrf, 'action' => 'manual_client', 'callback' => $cb]);
        $this->assertSame(200, $st);
        $this->assertMatchesRegularExpression('~<code>(c_[a-f0-9]{32})</code>~', $html);
        $this->assertStringContainsString($this->server->base . '/oauth/token', $html);
        preg_match('~<code>(c_[a-f0-9]{32})</code>~', $html, $m);
        [$st, , $html] = $this->http('GET', '/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => $m[1],
            'redirect_uri' => $cb, 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'state' => 'x']));
        $this->assertSame(200, $st, 'the hand-made client can start a sign-in');
        $this->assertStringNotContainsString('Unknown app', $html);

        $this->assertSame(302, $this->http('POST', '/admin/account?email=alice%40example.test', ['csrf' => $csrf, 'action' => 'remove'])[0]);
        $this->assertStringNotContainsString('alice@example.test', $this->config());

        // Sign out and in again.
        $this->http('POST', '/admin/logout', ['csrf' => $csrf]);
        $this->assertStringEndsWith('/admin/login', $this->http('GET', '/admin')[1]['location']);
        $this->assertSame(403, $this->http('POST', '/admin/login', ['login' => self::ME['login'], 'password' => 'wrong password!'])[0]);
        $this->assertSame(302, $this->http('POST', '/admin/login', ['login' => self::ME['login'], 'password' => self::PASSWORD])[0]);
        $this->assertSame(200, $this->http('GET', '/admin')[0]);
    }

    public function testUnfinishedSetupLocksItself(): void
    {
        (new FileStore($this->dataDir . '/admin.php'))->transaction(function (array &$d): void {
            $d['setup_started'] = time() - 7200;
        });
        [$st, , $html] = $this->http('GET', '/setup');
        $this->assertSame(403, $st);
        $this->assertStringContainsString('admin.php', $html);
        $this->assertStringNotContainsString('name="password"', $html);
    }

    /** @return array{0: int, 1: string} */
    private function redirect(string $method, string $path): array
    {
        [$st, $h] = $this->http($method, $path);
        return [$st, $h['location'] ?? ''];
    }
}
