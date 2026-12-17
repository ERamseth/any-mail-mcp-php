<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/**
 * Installation configuration, stored as data/config.php (a PHP file that returns an array,
 * so it prints nothing even if a misconfigured web server executes it).
 *
 * Shape:
 *   users                array         people and their mailboxes, see Users
 *   admin_password_hash  string|null   only in installations from before Users; migrated on first request
 *   public_url           string|null   override for the base URL (default: detected per request)
 *   trust_proxy          bool          honour X-Forwarded-Proto / -Host from a reverse proxy
 *   oauth_redirect_hosts string[]      hosts that OAuth clients may redirect to
 *   api_tokens           array         [sha256(token) => ['name' => ..., 'created' => ts, 'user' => id]]
 *   accounts             array         [email => account], see Account::normalize()
 */
final class Config
{
    public const DEFAULT_REDIRECT_HOSTS = ['claude.ai', 'claude.com', 'chatgpt.com', 'localhost', '127.0.0.1'];

    /** @var array the settings as loaded (or last saved), to tell which entries this request changed */
    private array $base;

    private function __construct(
        public readonly string $appDir,
        public readonly string $dataDir,
        private array $data,
    ) {
        $this->base = $data;
    }

    public static function load(string $appDir): self
    {
        $dataDir = self::locateDataDir($appDir);
        return new self($appDir, $dataDir, self::read($dataDir . '/config.php'));
    }

    private static function read(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $loaded = (static fn (string $f) => require $f)($file);
        if (!is_array($loaded)) {
            throw new RuntimeException('data/config.php does not return an array');
        }
        return $loaded;
    }

    /**
     * Data lives outside the web root when possible: ANY_MAIL_MCP_DATA env var, then a sibling
     * folder "<app>-data" next to the app folder, then "data/" inside the app (protected by .htaccess
     * and by PHP guards in every file written there).
     */
    public static function locateDataDir(string $appDir): string
    {
        $env = getenv('ANY_MAIL_MCP_DATA');
        if (is_string($env) && $env !== '') {
            return rtrim($env, '/');
        }
        $sibling = self::siblingDir($appDir);
        if (is_dir($sibling)) {
            return $sibling;
        }
        $inside = $appDir . '/data';
        return self::moveOutOfWebRoot($inside, $sibling) ? $sibling : $inside;
    }

    private static function siblingDir(string $appDir): string
    {
        return dirname($appDir) . '/' . basename($appDir) . '-data';
    }

    /**
     * Moves data/ out of the web root without the admin doing anything: only when the folder next to the app
     * is outside the web root and may be created. A fresh install starts there; an existing data/ folder is moved
     * once (a rename, so the files keep their permissions). Not on the built-in development server.
     */
    private static function moveOutOfWebRoot(string $inside, string $sibling): bool
    {
        if (PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli' || !self::outsideWebRoot($sibling) || !@is_writable(dirname($sibling))) {
            return false;
        }
        $lock = @fopen(dirname($sibling) . '/.' . basename($sibling) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return false;
        }
        try {
            if (is_dir($sibling)) {
                return true; // another request just did it
            }
            $ok = is_dir($inside) ? @rename($inside, $sibling) : @mkdir($sibling, 0700);
            if ($ok) {
                @chmod($sibling, 0700);
                error_log('any-mail-mcp: data folder is now ' . $sibling . ' (outside the web root)');
            }
            return $ok;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink(dirname($sibling) . '/.' . basename($sibling) . '.lock');
        }
    }

    private static function outsideWebRoot(string $dir): bool
    {
        $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($root === false || $root === '') {
            return false; // unknown web root: don't guess
        }
        $parent = realpath(dirname($dir));
        return $parent !== false && !str_starts_with($parent . '/' . basename($dir) . '/', rtrim($root, '/') . '/');
    }

    /** True when the data folder is reachable below the web root (then admins see a hint). */
    public function dataInWebRoot(): bool
    {
        $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $data = realpath($this->dataDir);
        return PHP_SAPI !== 'cli-server' && $root !== false && $root !== '' && $data !== false && str_starts_with($data . '/', rtrim($root, '/') . '/');
    }

    public function ensureDataDir(): void
    {
        if (!is_dir($this->dataDir) && !@mkdir($this->dataDir, 0700, true) && !is_dir($this->dataDir)) {
            throw new RuntimeException('Cannot create data directory ' . $this->dataDir);
        }
        $ht = $this->dataDir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\nDeny from all\n");
        }
        $idx = $this->dataDir . '/index.html';
        if (!is_file($idx)) {
            @file_put_contents($idx, '');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    /**
     * Read-modify-save for one stored account. $fn gets the raw stored entry ([] if there is none)
     * and returns the new entry, or null to remove the account.
     * @param callable(array): ?array $fn
     */
    public function updateAccount(string $email, callable $fn): void
    {
        $all = $this->get('accounts', []);
        $raw = $fn(is_array($all[$email] ?? null) ? $all[$email] : []);
        if ($raw === null) {
            unset($all[$email]);
        } else {
            $all[$email] = $raw;
        }
        $this->set('accounts', $all);
        $this->save();
    }

    public function isInstalled(): bool
    {
        return ($this->data['users'] ?? []) !== []
            || (is_string($this->data['admin_password_hash'] ?? null) && $this->data['admin_password_hash'] !== '');
    }

    /** @return array<string, array> accounts keyed by lower-case e-mail */
    public function accounts(): array
    {
        $out = [];
        foreach ((array) ($this->data['accounts'] ?? []) as $key => $acc) {
            if (is_array($acc)) {
                $out[strtolower((string) $key)] = Account::normalize($acc + ['email' => (string) $key]);
            }
        }
        return $out;
    }

    public function account(string $email): array
    {
        $acc = $this->accounts()[strtolower(trim($email))] ?? null;
        if ($acc === null) {
            throw new UserError('Unknown account "' . $email . '". Use list_accounts to see the configured accounts.');
        }
        return $acc;
    }

    public function redirectHosts(): array
    {
        $hosts = $this->data['oauth_redirect_hosts'] ?? self::DEFAULT_REDIRECT_HOSTS;
        return array_values(array_filter(array_map('strtolower', (array) $hosts), 'is_string'));
    }

    /**
     * Saves what this request changed. Another request may have saved in the meantime (an account test
     * can take a minute), so the file is read again under a lock and only the changed settings are
     * written into it: for maps such as accounts, users and api_tokens, only the changed entries.
     */
    public function save(): void
    {
        $this->ensureDataDir();
        $file = $this->dataDir . '/config.php';
        $lock = fopen($file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock config.php');
        }
        try {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            $data = self::merge($this->base, $this->data, self::read($file));
            $php = "<?php\n// any-mail-mcp-php configuration. Managed by setup/admin; edit with care.\nreturn "
                . var_export($data, true) . ";\n";
            self::atomicWrite($file, $php);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            $this->data = $this->base = $data;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Applies the difference between $base and $ours to $current, entry by entry inside maps. */
    private static function merge(array $base, array $ours, array $current): array
    {
        $isMap = fn (mixed $v): bool => is_array($v) && ($v === [] || !array_is_list($v));
        foreach (array_unique(array_merge(array_keys($base), array_keys($ours))) as $k) {
            $was = $base[$k] ?? null;
            $now = $ours[$k] ?? null;
            if ($now === $was && array_key_exists($k, $ours) === array_key_exists($k, $base)) {
                continue;
            }
            if ($isMap($was) && $isMap($now) && $isMap($current[$k] ?? null)) {
                foreach (array_unique(array_merge(array_keys($was), array_keys($now))) as $entry) {
                    if (($now[$entry] ?? null) === ($was[$entry] ?? null) && array_key_exists($entry, $now) === array_key_exists($entry, $was)) {
                        continue;
                    }
                    if (array_key_exists($entry, $now)) {
                        $current[$k][$entry] = $now[$entry];
                    } else {
                        unset($current[$k][$entry]);
                    }
                }
            } elseif (array_key_exists($k, $ours)) {
                $current[$k] = $now;
            } else {
                unset($current[$k]);
            }
        }
        return $current;
    }

    public static function atomicWrite(string $file, string $contents): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $contents, LOCK_EX) !== strlen($contents)) { // reported by the exception below
            @unlink($tmp);
            throw new RuntimeException('Cannot write ' . basename($file));
        }
        @chmod($tmp, 0600);
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot replace ' . basename($file));
        }
    }
}
