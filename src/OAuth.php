<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * OAuth 2.1 authorization server for MCP clients (claude.ai, Claude Desktop/Code, ChatGPT):
 * RFC 8414 metadata, RFC 9728 protected-resource metadata, RFC 7591 dynamic client
 * registration, authorization code + PKCE (S256), rotating refresh tokens.
 * People sign in with their own login (see Users); every token belongs to one person, who only reaches their mailboxes.
 */
final class OAuth
{
    public const SCOPE = 'mail';
    private const ACCESS_TTL = 3600;
    private const REFRESH_TTL = 90 * 86400;
    private const CODE_TTL = 300;
    private const FORM_TTL = 900;
    private const CLIENT_IDLE_TTL = 180 * 86400;
    private const UNUSED_CLIENT_TTL = 7 * 86400; // registered, but nobody ever signed in with it
    private const MAX_CLIENTS = 200;
    private const MAX_FORMS = 500;        // open sign-in forms, all clients together
    private const MAX_FORMS_PER_IP = 60;  // per hour
    private const MAX_FAILS = 5;          // per IP address
    private const MAX_LOGIN_FAILS = 20;   // per login, across all addresses (slows distributed guessing)
    private const FAIL_WINDOW = 900;

    public function __construct(private readonly Config $cfg, private readonly FileStore $store)
    {
    }

    public static function forConfig(Config $cfg): self
    {
        return new self($cfg, new FileStore($cfg->dataDir . '/oauth.php'));
    }

    // ---------------------------------------------------------------- metadata

    public function authorizationServerMetadata(string $base): array
    {
        return [
            'issuer' => $base,
            'authorization_endpoint' => $base . '/oauth/authorize',
            'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => [self::SCOPE],
        ];
    }

    public function protectedResourceMetadata(string $base): array
    {
        return [
            'resource' => $base,
            'authorization_servers' => [$base],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'any-mail-mcp-php',
        ];
    }

    public function challengeHeader(string $base): string
    {
        return 'WWW-Authenticate: Bearer resource_metadata="' . $base . '/.well-known/oauth-protected-resource"';
    }

    /** Stores a new static API token acting as $user ($expires 0 = never) and returns it; only its hash is kept. */
    public static function createApiToken(Config $cfg, string $name, string $user, int $expires = 0): string
    {
        $token = 'amm_' . bin2hex(random_bytes(24));
        $tokens = (array) $cfg->get('api_tokens', []);
        $tokens[hash('sha256', $token)] = ['name' => $name, 'created' => time(), 'user' => $user, 'expires' => $expires];
        $cfg->set('api_tokens', $tokens);
        $cfg->save();
        return $token;
    }

    /** @return array<string, array> static API tokens by hash: one person's, or everyone's */
    public function apiTokens(?string $user = null): array
    {
        return array_filter((array) $this->cfg->get('api_tokens', []),
            fn ($t) => is_array($t) && ($user === null || Users::ownerOf($t) === $user));
    }

    /** Deletes the static API tokens with these hashes, as far as they belong to $user (null: whoever owns them). */
    public function deleteApiTokens(array $hashes, ?string $user = null): void
    {
        $gone = array_intersect_key($this->apiTokens($user), array_flip($hashes));
        if ($gone !== []) {
            $this->cfg->set('api_tokens', array_diff_key((array) $this->cfg->get('api_tokens', []), $gone));
            $this->cfg->save();
        }
    }

    // ---------------------------------------------------------------- token validation

    /**
     * For a valid access token (OAuth or static API token) of an existing person:
     * [client => id or "api:<name>", app => display name, user => person id, person => that person's record]; else null.
     */
    public function authenticate(?string $token): ?array
    {
        if ($token === null || $token === '' || strlen($token) > 200) {
            return null;
        }
        $hash = hash('sha256', $token);
        $api = $this->cfg->get('api_tokens', []);
        $apiToken = is_array($api) && is_array($api[$hash] ?? null) ? $api[$hash] : null;
        if ($apiToken !== null) {
            if ((int) ($apiToken['expires'] ?? 0) !== 0 && $apiToken['expires'] < time()) {
                return null;
            }
            $name = $apiToken['name'] ?? 'token';
            $r = ['client' => 'api:' . $name, 'app' => 'Token "' . $name . '"', 'user' => Users::ownerOf($apiToken)];
        } elseif (preg_match('/^[a-f0-9]{64}$/D', $token)) {
            $r = $this->store->transaction(function (array &$d) use ($hash): ?array {
                $this->purge($d);
                $t = $d['tokens'][$hash] ?? null;
                if (($t['kind'] ?? '') !== 'access') {
                    return null;
                }
                $user = Users::ownerOf($t);
                // Stamped at most once a minute, so that not every request rewrites the whole store.
                if (isset($d['clients'][$t['client']]) && ($d['clients'][$t['client']]['users'][$user] ?? 0) < time() - 60) {
                    $d['clients'][$t['client']]['last_used'] = time();
                    $d['clients'][$t['client']]['users'][$user] = time();
                }
                return ['client' => $t['client'], 'app' => (string) ($d['clients'][$t['client']]['name'] ?? 'App'), 'user' => $user];
            });
        } else {
            return null;
        }
        $person = $r !== null ? (new Users($this->cfg))->get($r['user']) : null;
        return $person !== null ? $r + ['person' => $person] : null;
    }

    // ---------------------------------------------------------------- registration (RFC 7591)

    public function register(): never
    {
        if (Http::method() !== 'POST') {
            $this->error('invalid_request', 'POST required', 405);
        }
        $in = Http::jsonBody();
        if ($in === null) {
            $this->error('invalid_client_metadata', 'JSON body required');
        }
        $uris = $in['redirect_uris'] ?? null;
        if (!is_array($uris) || $uris === [] || count($uris) > 10) {
            $this->error('invalid_redirect_uri', 'redirect_uris must list 1-10 URIs');
        }
        foreach ($uris as $u) {
            if (!is_string($u) || !$this->redirectAllowed($u)) {
                $this->error('invalid_redirect_uri', 'Redirect URI not allowed: ' . (is_string($u) ? $u : '?')
                    . '. Allowed hosts: ' . implode(', ', $this->cfg->redirectHosts()));
            }
        }
        $method = $in['token_endpoint_auth_method'] ?? 'none';
        if (!in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            $method = 'none';
        }
        $name = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string) ($in['client_name'] ?? '')) ?? '');
        $name = mb_substr($name !== '' ? $name : parse_url($uris[0], PHP_URL_HOST), 0, 80);
        $created = $this->createClient($name, $uris, $method, Http::clientIp($this->cfg));
        if ($created === null) {
            $this->error('temporarily_unavailable', 'Too many client registrations, try again later', 429);
        }
        [$id, $secret] = $created;

        $out = [
            'client_id' => $id,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'scope' => self::SCOPE,
        ];
        if ($secret !== null) {
            $out += ['client_secret' => $secret, 'client_secret_expires_at' => 0];
        }
        Http::json($out, 201);
    }

    /**
     * Stores a new OAuth client (redirect URIs must already be checked). Also used by the admin area for apps whose
     * automatic registration is blocked, e.g. by a hoster's firewall.
     * @param list<string> $uris
     * @return array{0: string, 1: ?string}|null [client id, secret or null], null when the registration limit is reached
     */
    public function createClient(string $name, array $uris, string $method, string $ip): ?array
    {
        $id = 'c_' . bin2hex(random_bytes(16));
        $secret = $method === 'none' ? null : bin2hex(random_bytes(32));
        $ok = $this->store->transaction(function (array &$d) use ($id, $name, $uris, $method, $secret, $ip): bool {
            $this->purge($d);
            $recent = $d['registrations'][$ip] ?? []; // purge() keeps only the last hour
            if (count($recent) >= 20) {
                return false;
            }
            if (count($d['clients'] ?? []) >= self::MAX_CLIENTS) {
                // Full: make room by dropping the oldest client nobody ever signed in with, so that
                // mass registrations cannot block real apps from connecting.
                $unused = array_filter($d['clients'], [self::class, 'unused']);
                if ($unused === []) {
                    return false;
                }
                uasort($unused, fn ($a, $b) => ($a['created'] ?? 0) <=> ($b['created'] ?? 0));
                unset($d['clients'][array_key_first($unused)]);
            }
            $recent[] = time();
            $d['registrations'][$ip] = $recent;
            $d['clients'][$id] = [
                'name' => $name,
                'redirect_uris' => array_values($uris),
                'auth' => $method,
                'secret_hash' => $secret === null ? null : hash('sha256', $secret),
                'created' => time(),
                'last_used' => time(),
            ];
            return true;
        });
        return $ok ? [$id, $secret] : null;
    }

    // ---------------------------------------------------------------- authorization endpoint

    public function authorize(string $base): never
    {
        if (!$this->cfg->isInstalled()) {
            $this->page('Not set up yet', '<p>Finish the setup first: open <code>' . Http::e($base) . '/setup</code>.</p>', 503);
        }
        if (Http::method() === 'POST') {
            $this->authorizeSubmit($base);
        }
        $p = $_GET;
        $client = $this->clientFor($p);
        $nonce = bin2hex(random_bytes(32));
        $keep = array_intersect_key($p, array_flip(['client_id', 'redirect_uri', 'code_challenge', 'resource', 'state']));
        $keep = array_map(fn ($v) => is_string($v) ? $v : '', $keep);
        $ip = Http::clientIp($this->cfg);
        $stored = $this->store->transaction(function (array &$d) use ($nonce, $keep, $ip): bool {
            $this->purge($d);
            if (count($d['forms'][$ip] ?? []) >= self::MAX_FORMS_PER_IP) {
                return false;
            }
            $d['forms'][$ip][] = time();
            $forms = array_filter($d['tokens'] ?? [], fn ($t) => ($t['kind'] ?? '') === 'form');
            if (count($forms) >= self::MAX_FORMS) {
                uasort($forms, fn ($a, $b) => $a['exp'] <=> $b['exp']);
                unset($d['tokens'][array_key_first($forms)]); // the oldest open form expires early
            }
            $d['tokens'][hash('sha256', $nonce)] = ['kind' => 'form', 'exp' => time() + self::FORM_TTL, 'params' => $keep];
            return true;
        });
        if (!$stored) {
            $this->page('Too many attempts', '<p>Too many sign-in forms were opened from your address. Wait an hour and try again.</p>', 429);
        }
        $host = (string) parse_url($keep['redirect_uri'], PHP_URL_HOST);
        $body = '<p><strong>' . Http::e($client['name']) . '</strong> wants access to the mailboxes of this server.</p>'
            . '<p class="muted">After you allow it, you will be sent back to <strong>' . Http::e($host) . '</strong>.</p>'
            . '<form method="post" action="' . Http::e($base) . '/oauth/authorize">'
            . '<input type="hidden" name="nonce" value="' . $nonce . '">'
            . '<label for="login">Your e-mail</label>'
            . '<input id="login" type="text" name="login" autocomplete="username" autocapitalize="none" autofocus required>'
            . '<label for="pw">Password</label>'
            . '<input id="pw" type="password" name="password" autocomplete="current-password" required>'
            . '<p class="muted">Use the login you got from your administrator. ' . Http::e($client['name']) . ' will see the mailboxes you have access to.</p>'
            . '<div class="row"><button type="submit" name="decision" value="allow">Allow access</button>'
            . '<button type="submit" name="decision" value="deny" class="secondary" formnovalidate>Deny</button></div></form>';
        $this->page('Connect ' . $client['name'], $body, 200, [$this->origin($keep['redirect_uri'])]);
    }

    private function authorizeSubmit(string $base): never
    {
        $nonce = is_string($_POST['nonce'] ?? null) ? $_POST['nonce'] : '';
        $form = $this->store->transaction(function (array &$d) use ($nonce): ?array {
            $this->purge($d);
            $key = hash('sha256', $nonce);
            $f = $d['tokens'][$key] ?? null;
            if (($f['kind'] ?? '') !== 'form') {
                return null;
            }
            return $f['params'];
        });
        if ($form === null) {
            $this->page('Expired', '<p>This login form has expired. Start connecting again from your app.</p>', 400);
        }
        $client = $this->clientFor($form + ['response_type' => 'code', 'code_challenge_method' => 'S256']);
        $redirect = $form['redirect_uri'];
        $sep = str_contains($redirect, '?') ? '&' : '?';
        $state = ($form['state'] ?? '') !== '' ? '&state=' . rawurlencode($form['state']) : ''; // state is optional

        if (($_POST['decision'] ?? '') !== 'allow') {
            $this->consumeForm($nonce);
            Http::redirect($redirect . $sep . 'error=access_denied' . $state . '&iss=' . rawurlencode($base));
        }

        $ip = Http::clientIp($this->cfg);
        $str = fn (string $k) => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        [$user, $problem] = $this->checkLogin($ip, $str('login'), $str('password'));
        if ($user === null) {
            $this->page('Sign-in failed', '<p>' . Http::e((string) $problem) . '</p><p>Go back in your browser and try again.</p>', 403);
        }
        $this->consumeForm($nonce);
        $code = bin2hex(random_bytes(32));
        $this->store->transaction(function (array &$d) use ($code, $form, $client, $user): void {
            $d['tokens'][hash('sha256', $code)] = [
                'kind' => 'code', 'exp' => time() + self::CODE_TTL, 'client' => $client['id'], 'user' => $user,
                'redirect_uri' => $form['redirect_uri'], 'challenge' => $form['code_challenge'],
            ];
        });
        Http::redirect($redirect . $sep . 'code=' . $code . $state . '&iss=' . rawurlencode($base));
    }

    /**
     * Login check, rate-limited per IP and per login. An attempt counts as failed until the password turns out
     * to be right, so guesses sent at the same time cannot all pass on the old count.
     * @return array{0: ?string, 1: ?string} person id, or null and a message
     */
    public function checkLogin(string $ip, string $login, string $password): array
    {
        $loginKey = 'login:' . hash('sha256', strtolower(trim($login)));
        $now = time();
        $blocked = $this->store->transaction(function (array &$d) use ($ip, $loginKey, $now): bool {
            $this->purge($d);
            $recent = fn (string $k) => count(array_filter($d['fails'][$k] ?? [], fn ($t) => $t > $now - self::FAIL_WINDOW));
            if ($recent($ip) >= self::MAX_FAILS || $recent($loginKey) >= self::MAX_LOGIN_FAILS) {
                return true;
            }
            $d['fails'][$ip][] = $d['fails'][$loginKey][] = $now;
            return false;
        });
        if ($blocked) {
            return [null, 'Too many failed attempts. Try again in 15 minutes.'];
        }
        $id = (new Users($this->cfg))->verify($login, $password);
        if ($id !== null) {
            $this->store->transaction(function (array &$d) use ($ip, $loginKey, $now): void {
                foreach ([$ip, $loginKey] as $k) {
                    $i = array_search($now, $d['fails'][$k] ?? [], true);
                    if ($i !== false) {
                        array_splice($d['fails'][$k], $i, 1);
                    }
                }
            });
            return [$id, null];
        }
        usleep(random_int(200000, 500000));
        return [null, 'E-mail or password is not correct.'];
    }

    private function consumeForm(string $nonce): void
    {
        $this->store->transaction(function (array &$d) use ($nonce): void {
            unset($d['tokens'][hash('sha256', $nonce)]);
        });
    }

    // ---------------------------------------------------------------- token endpoint

    public function token(): never
    {
        if (Http::method() !== 'POST') {
            $this->error('invalid_request', 'POST required', 405);
        }
        $p = $_POST;
        if ($p === [] && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json')) {
            $p = Http::jsonBody() ?? [];
        }
        [$clientId, $secret] = $this->clientCredentials($p);
        $grant = (string) ($p['grant_type'] ?? '');
        $result = $this->store->transaction(function (array &$d) use ($p, $clientId, $secret, $grant): array {
            $this->purge($d);
            $client = $d['clients'][$clientId] ?? null;
            if ($client === null) {
                return ['error' => 'invalid_client'];
            }
            if ($client['auth'] !== 'none' && ($secret === null || !hash_equals((string) $client['secret_hash'], hash('sha256', $secret)))) {
                return ['error' => 'invalid_client'];
            }
            if ($grant === 'authorization_code') {
                $key = hash('sha256', (string) ($p['code'] ?? ''));
                $c = $d['tokens'][$key] ?? null;
                unset($d['tokens'][$key]);
                $verifier = (string) ($p['code_verifier'] ?? '');
                if (($c['kind'] ?? '') !== 'code' || $c['client'] !== $clientId
                    || (string) ($p['redirect_uri'] ?? $c['redirect_uri']) !== $c['redirect_uri']
                    || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)
                    || !hash_equals($c['challenge'], self::b64url(hash('sha256', $verifier, true)))) {
                    return ['error' => 'invalid_grant'];
                }
                return $this->issue($d, $clientId, Users::ownerOf($c));
            }
            if ($grant === 'refresh_token') {
                $key = hash('sha256', (string) ($p['refresh_token'] ?? ''));
                $r = $d['tokens'][$key] ?? null;
                if (($r['kind'] ?? '') !== 'refresh' || $r['client'] !== $clientId) {
                    return ['error' => 'invalid_grant'];
                }
                unset($d['tokens'][$key]);
                return $this->issue($d, $clientId, Users::ownerOf($r));
            }
            return ['error' => 'unsupported_grant_type'];
        });
        if (isset($result['error'])) {
            $this->error($result['error'], null, $result['error'] === 'invalid_client' ? 401 : 400);
        }
        Http::json($result, 200, ['Pragma: no-cache']);
    }

    private function issue(array &$d, string $client, string $user): array
    {
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $d['tokens'][hash('sha256', $access)] = ['kind' => 'access', 'client' => $client, 'user' => $user, 'exp' => time() + self::ACCESS_TTL];
        $d['tokens'][hash('sha256', $refresh)] = ['kind' => 'refresh', 'client' => $client, 'user' => $user, 'exp' => time() + self::REFRESH_TTL];
        $d['clients'][$client]['last_used'] = time();
        $d['clients'][$client]['users'][$user] = time();
        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh, 'scope' => self::SCOPE];
    }

    /** @return array{0: string, 1: ?string} */
    private function clientCredentials(array $p): array
    {
        $id = is_string($p['client_id'] ?? null) ? $p['client_id'] : '';
        $secret = is_string($p['client_secret'] ?? null) ? $p['client_secret'] : null;
        $basic = $_SERVER['PHP_AUTH_USER'] ?? null;
        if (is_string($basic) && $basic !== '') {
            $id = urldecode($basic);
            $secret = urldecode((string) ($_SERVER['PHP_AUTH_PW'] ?? ''));
        }
        return [$id, $secret];
    }

    // ---------------------------------------------------------------- connected clients (admin)

    /**
     * Apps that someone signed in to: one row per app and person.
     * @return list<array{id: string, name: string, redirect_host: ?string, user: string, last_used: int, created: int}>
     */
    public function clients(?string $user = null): array
    {
        return $this->store->transaction(function (array &$d) use ($user): array {
            $this->purge($d);
            $live = [];
            foreach ($d['tokens'] ?? [] as $t) {
                if (in_array($t['kind'] ?? '', ['access', 'refresh'], true)) {
                    $live[$t['client'] . '|' . Users::ownerOf($t)] = true;
                }
            }
            $out = [];
            foreach ($d['clients'] ?? [] as $id => $c) {
                foreach ((array) ($c['users'] ?? [Users::LEGACY_ADMIN => $c['last_used']]) as $uid => $last) {
                    if (isset($live[$id . '|' . $uid]) && ($user === null || $user === (string) $uid)) {
                        $out[] = ['id' => (string) $id, 'name' => $c['name'], 'redirect_host' => parse_url($c['redirect_uris'][0] ?? '', PHP_URL_HOST),
                            'user' => (string) $uid, 'last_used' => (int) $last, 'created' => (int) $c['created']];
                    }
                }
            }
            return $out;
        });
    }

    /** Signs a person out of an app (all people when $user is null); the app has to sign in again. */
    public function revokeClient(string $id, ?string $user = null): void
    {
        $this->store->transaction(function (array &$d) use ($id, $user): void {
            foreach ($d['tokens'] ?? [] as $k => $t) {
                if (($t['client'] ?? null) === $id && ($user === null || Users::ownerOf($t) === $user)) {
                    unset($d['tokens'][$k]);
                }
            }
            if ($user === null) {
                unset($d['clients'][$id]);
            } else {
                unset($d['clients'][$id]['users'][$user]);
            }
        });
    }

    /** Ends every app sign-in of a person and deletes their access tokens (when they are removed or their password changes). */
    public function revokeUser(string $user): void
    {
        $this->store->transaction(function (array &$d) use ($user): void {
            foreach ($d['tokens'] ?? [] as $k => $t) {
                if (Users::ownerOf($t) === $user) {
                    unset($d['tokens'][$k]);
                }
            }
        });
        $this->deleteApiTokens(array_keys($this->apiTokens($user)), $user);
    }

    // ---------------------------------------------------------------- helpers

    public function redirectAllowed(string $uri): bool
    {
        // Browsers and parse_url() can disagree on the host ("https://evil.com\@claude.ai/" goes to evil.com),
        // so only plain URIs are accepted: no backslash, whitespace or user info, a plain host name, and the
        // URI must start exactly with scheme://host[:port] as parsed.
        if (preg_match('/[\\\\\s\x00-\x1f\x7f]/', $uri)) {
            return false;
        }
        $u = parse_url($uri);
        if (!is_array($u) || isset($u['fragment']) || isset($u['user']) || isset($u['pass']) || !isset($u['scheme'], $u['host'])) {
            return false;
        }
        if ($u['host'] !== '[::1]' && !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/iD', $u['host'])) {
            return false;
        }
        $authority = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        if (!preg_match('~^' . preg_quote($authority, '~') . '(?:[/?]|$)~iD', $uri)) {
            return false;
        }
        $host = strtolower(trim($u['host'], '[]'));
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($u['scheme'] !== 'https' && !($u['scheme'] === 'http' && $local)) {
            return false;
        }
        foreach ($this->cfg->redirectHosts() as $allowed) {
            $allowed = trim($allowed, '[]');
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }
        return false;
    }

    /** Validates authorization request parameters and returns the registered client. */
    private function clientFor(array $p): array
    {
        $id = is_string($p['client_id'] ?? null) ? $p['client_id'] : '';
        $redirect = is_string($p['redirect_uri'] ?? null) ? $p['redirect_uri'] : '';
        $client = $this->store->read()['clients'][$id] ?? null;
        if ($client === null) {
            $this->page('Unknown app', '<p>This app is not registered here (any more). Remove the connector in your app and add it again.</p>', 400);
        }
        if (array_filter($client['redirect_uris'], fn ($u) => self::sameRedirect($u, $redirect)) === []) {
            $this->page('Invalid request', '<p>The redirect address does not match the registered app.</p>', 400);
        }
        $resource = (string) ($p['resource'] ?? '');
        if (($p['response_type'] ?? '') !== 'code' || ($p['code_challenge_method'] ?? '') !== 'S256'
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) ($p['code_challenge'] ?? ''))
            || ($resource !== '' && !$this->resourceMatches($resource))) {
            $this->page('Invalid request', '<p>The app sent an incomplete or unsupported authorization request (PKCE S256 required).</p>', 400);
        }
        return $client + ['id' => $id];
    }

    /**
     * Whether a redirect address is the registered one. Apps on the person's own computer open a free port
     * for each sign-in, so for http on a local address the port does not matter (RFC 8252, 7.3).
     */
    private static function sameRedirect(string $registered, string $given): bool
    {
        $local = '~^(http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::\d{1,5})?(?=[/?]|$)~iD';
        return $registered === $given || (preg_match($local, $registered) && preg_match($local, $given)
            && preg_replace($local, '$1', $registered) === preg_replace($local, '$1', $given));
    }

    private function resourceMatches(string $resource): bool
    {
        $base = Http::baseUrl($this->cfg);
        $r = rtrim($resource, '/');
        return in_array($r, [$base, $base . '/mcp', $base . '/index.php'], true);
    }

    /** A client nobody ever got a token for (issue() and authenticate() record who used it). */
    private static function unused(array $c): bool
    {
        return empty($c['users']) && ($c['last_used'] ?? 0) <= ($c['created'] ?? 0);
    }

    private function purge(array &$d): void
    {
        $now = time();
        foreach ($d['tokens'] ?? [] as $k => $t) {
            if (($t['exp'] ?? 0) < $now) {
                unset($d['tokens'][$k]);
            }
        }
        foreach ($d['clients'] ?? [] as $k => $c) {
            if (($c['last_used'] ?? 0) < $now - self::CLIENT_IDLE_TTL
                || (self::unused($c) && ($c['created'] ?? 0) < $now - self::UNUSED_CLIENT_TTL)) {
                unset($d['clients'][$k]);
            }
        }
        foreach (['fails', 'registrations', 'forms'] as $bucket) {
            foreach ($d[$bucket] ?? [] as $ip => $list) {
                $list = array_values(array_filter($list, fn ($t) => $t > $now - 3600));
                if ($list === []) {
                    unset($d[$bucket][$ip]);
                } else {
                    $d[$bucket][$ip] = $list;
                }
            }
        }
    }

    private function origin(string $url): string
    {
        $u = parse_url($url);
        return ($u['scheme'] ?? 'https') . '://' . ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '');
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function error(string $code, ?string $description = null, int $status = 400): never
    {
        Http::json(array_filter(['error' => $code, 'error_description' => $description]), $status);
    }

    private function page(string $title, string $body, int $status = 200, array $formTargets = []): never
    {
        Http::html(Page::render($title, $body), $status, $formTargets);
    }
}
