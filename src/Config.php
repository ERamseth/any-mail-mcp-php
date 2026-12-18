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
    /** Claude on the web, in its desktop app and on the phone. ChatGPT (chatgpt.com) and apps on the same computer (localhost, 127.0.0.1) are added by an admin. */
    public const DEFAULT_REDIRECT_HOSTS = ['claude.ai', 'claude.com'];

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
        $inside = $appDir . '/data';
        if (self::inUse($sibling, $inside)) {
            return $sibling;
        }
        return self::moveOutOfWebRoot($inside, $sibling) ? $sibling : $inside;
    }

    /** A sibling folder that was only just created (nothing moved into it yet) must not hide the settings still in data/. */
    private static function inUse(string $sibling, string $inside): bool
    {
        return is_dir($sibling) && (is_file($sibling . '/config.php') || !is_file($inside . '/config.php'));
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
            if (self::inUse($sibling, $inside)) {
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
        $this->update(function (array &$data) use ($email, $fn): void {
            $raw = $fn(is_array($data['accounts'][$email] ?? null) ? $data['accounts'][$email] : []);
            if ($raw === null) {
                unset($data['accounts'][$email]);
            } else {
                $data['accounts'][$email] = $raw;
            }
        });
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

    /** Saves what this request changed with set(), see update(). */
    public function save(): void
    {
        $this->update(static fn () => null);
    }

    /**
     * Changes the settings as they are stored now: another request may have saved since this one started
     * (an account test can take a minute), so the file is read again under a lock before $fn changes it.
     * Anything changed with set() before is applied first: for maps such as accounts and users, only the changed entries.
     * $fn must not call save() or update() itself.
     * @template T
     * @param callable(array &$data): T $fn
     * @return T
     */
    public function update(callable $fn): mixed
    {
        $this->ensureDataDir();
        $file = $this->dataDir . '/config.php';
        return FileStore::locked($file, function () use ($file, $fn): mixed {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            $current = self::read($file);
            $data = self::merge($this->base, $this->data, $current);
            $result = $fn($data);
            if ($data !== $current) {
                self::atomicWrite($file, "<?php\n// any-mail-mcp-php configuration. Managed by setup/admin; edit with care.\nreturn "
                    . var_export($data, true) . ";\n");
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($file, true);
                }
            }
            $this->data = $this->base = $data;
            return $result;
        });
    }

    /** Applies the difference between $base and $ours to $current: per setting, and per entry of a setting that is a map. */
    private static function merge(array $base, array $ours, array $current, bool $entries = true): array
    {
        $isMap = fn (mixed $v): bool => is_array($v) && ($v === [] || !array_is_list($v));
        foreach (array_keys($base + $ours) as $k) {
            if (!array_key_exists($k, $ours)) {
                unset($current[$k]);
            } elseif (!array_key_exists($k, $base) || $base[$k] !== $ours[$k]) {
                $current[$k] = $entries && $isMap($base[$k] ?? null) && $isMap($ours[$k]) && $isMap($current[$k] ?? null)
                    ? self::merge($base[$k], $ours[$k], $current[$k], false)
                    : $ours[$k];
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
