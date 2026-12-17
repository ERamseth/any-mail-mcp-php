<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Config;
use AnyMailMcp\FileStore;
use AnyMailMcp\Http;

/**
 * Login session of one person: random cookie (HttpOnly, SameSite=Strict, Secure on HTTPS), stored hashed in
 * data/admin.php with a CSRF token and pending flash messages. Also remembers when setup started.
 */
final class Session
{
    public const COOKIE = 'amm_admin';
    private const TTL = 8 * 3600;            // idle timeout
    private const MAX_AGE = 7 * 86400;       // signed out after 7 days at the latest

    private ?string $id = null;
    private ?array $record = null;

    public function __construct(private readonly Config $cfg, private readonly FileStore $store)
    {
    }

    public static function forConfig(Config $cfg): self
    {
        return new self($cfg, new FileStore($cfg->dataDir . '/admin.php'));
    }

    public function store(): FileStore
    {
        return $this->store;
    }

    public function valid(): bool
    {
        if ($this->record !== null) {
            return true;
        }
        $id = $_COOKIE[self::COOKIE] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/', $id)) {
            return false;
        }
        $extended = false;
        $rec = $this->store->transaction(function (array &$d) use ($id, &$extended): ?array {
            foreach ($d['sessions'] ?? [] as $k => $s) {
                if ($s['exp'] < time() || ($s['started'] ?? time()) < time() - self::MAX_AGE) {
                    unset($d['sessions'][$k]);
                }
            }
            $key = hash('sha256', $id);
            if (!isset($d['sessions'][$key])) {
                return null;
            }
            // Extended at most once a minute, so that not every page view rewrites the store.
            if ($d['sessions'][$key]['exp'] < time() + self::TTL - 60) {
                $d['sessions'][$key]['exp'] = min(time() + self::TTL, ($d['sessions'][$key]['started'] ?? time()) + self::MAX_AGE);
                $extended = true;
            }
            return $d['sessions'][$key];
        });
        if ($rec === null) {
            return false;
        }
        $this->id = $id;
        $this->record = $rec;
        if ($extended) {
            $this->cookie($id, $rec['exp']); // the browser must keep it as long as the store does
        }
        return true;
    }

    public function start(string $user): void
    {
        $id = bin2hex(random_bytes(32));
        $rec = ['exp' => time() + self::TTL, 'started' => time(), 'user' => $user, 'csrf' => bin2hex(random_bytes(32)), 'flash' => []];
        $this->store->transaction(function (array &$d) use ($id, $rec): void {
            $d['sessions'][hash('sha256', $id)] = $rec;
        });
        $this->id = $id;
        $this->record = $rec;
        $this->cookie($id, time() + self::TTL);
    }

    public function end(): void
    {
        if ($this->id !== null) {
            $key = $this->key();
            $this->store->transaction(function (array &$d) use ($key): void {
                unset($d['sessions'][$key]);
            });
        }
        $this->cookie('', time() - 3600);
        $this->id = $this->record = null;
    }

    /** Id of the signed-in person (sessions from before Users belong to the migrated admin). */
    public function userId(): ?string
    {
        return $this->valid() ? \AnyMailMcp\Users::ownerOf($this->record) : null;
    }

    /** Ends every session of one person (password change, removal). */
    public function endAll(string $user): void
    {
        $this->store->transaction(function (array &$d) use ($user): void {
            foreach ($d['sessions'] ?? [] as $k => $s) {
                if (\AnyMailMcp\Users::ownerOf($s) === $user) {
                    unset($d['sessions'][$k]);
                }
            }
        });
    }

    public function csrf(): string
    {
        return (string) ($this->record['csrf'] ?? '');
    }

    public function checkCsrf(): bool
    {
        $t = $_POST['csrf'] ?? null;
        return is_string($t) && $this->csrf() !== '' && hash_equals($this->csrf(), $t);
    }

    public function flash(string $kind, string $message): void
    {
        $key = $this->key();
        $this->store->transaction(function (array &$d) use ($key, $kind, $message): void {
            if (isset($d['sessions'][$key])) {
                $d['sessions'][$key]['flash'][] = [$kind, $message];
            }
        });
        if ($this->record !== null) {
            $this->record['flash'][] = [$kind, $message];
        }
    }

    /** @return list<array{0: string, 1: string}> */
    public function takeFlash(): array
    {
        if (($this->record['flash'] ?? []) === []) {
            return []; // most page views: no need to open the store again
        }
        $this->record['flash'] = [];
        $key = $this->key();
        return $this->store->transaction(function (array &$d) use ($key): array {
            $f = $d['sessions'][$key]['flash'] ?? [];
            if (isset($d['sessions'][$key])) {
                $d['sessions'][$key]['flash'] = [];
            }
            return $f;
        });
    }

    /** Per-session scratch data (e.g. an account form in progress). */
    public function get(string $key): mixed
    {
        return $this->record['data'][$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        if ($value === null && $this->get($key) === null) {
            return;
        }
        $sid = $this->key();
        $this->store->transaction(function (array &$d) use ($sid, $key, $value): void {
            if (isset($d['sessions'][$sid])) {
                self::put($d['sessions'][$sid], $key, $value);
            }
        });
        if ($this->record !== null) {
            self::put($this->record, $key, $value);
        }
    }

    /** Sets $record['data'][$key], or removes it when $value is null. */
    private static function put(array &$record, string $key, mixed $value): void
    {
        if ($value === null) {
            unset($record['data'][$key]);
        } else {
            $record['data'][$key] = $value;
        }
    }

    /** Storage key of this session: the hash of its id, so the store never holds usable session ids. */
    private function key(): string
    {
        return hash('sha256', (string) $this->id);
    }

    private function cookie(string $value, int $expires): void
    {
        Http::setCookie($this->cfg, self::COOKIE, $value, $expires);
    }
}
