<?php
declare(strict_types=1);

namespace AnyMailMcp;

use Throwable;

/**
 * Tells admins when a newer release exists. Asks the public GitHub API for the latest release at most once a day,
 * only while an admin uses the admin area. Nothing about the installation is sent; admins can switch it off.
 */
final class UpdateCheck
{
    public const REPO = 'dave2sidefyn/any-mail-mcp-php';
    private const INTERVAL = 86400;
    private const RETRY_AFTER_ERROR = 6 * 3600;

    private readonly FileStore $store;

    public function __construct(private readonly Config $cfg, ?string $dataDir = null)
    {
        $this->store = new FileStore(($dataDir ?? $cfg->dataDir) . '/update.php');
    }

    public function enabled(): bool
    {
        // ANY_MAIL_MCP_NO_UPDATE_CHECK=1 turns it off for a whole server (and in the test suite)
        return $this->cfg->get('update_check', true) !== false && !getenv('ANY_MAIL_MCP_NO_UPDATE_CHECK');
    }

    /** @return array{version: string, url: string, date: ?string}|null the newer release, if there is one */
    public function available(bool $refresh = true): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $state = $this->state();
        $wait = ($state['error'] ?? null) !== null ? self::RETRY_AFTER_ERROR : self::INTERVAL;
        if ($refresh && ($state['checked'] ?? 0) < time() - $wait) {
            $state = $this->checkNow();
        }
        $latest = $state['latest'] ?? null;
        return is_array($latest) && version_compare($latest['version'], McpServer::VERSION, '>') ? $latest : null;
    }

    /** @return array{checked: int, latest: ?array, error: ?string} */
    public function state(): array
    {
        return $this->store->transaction(fn (array &$d) => $d) + ['checked' => 0, 'latest' => null, 'error' => null];
    }

    /** Asks GitHub now and stores the answer. */
    public function checkNow(): array
    {
        $latest = null;
        $error = null;
        try {
            $latest = self::parse($this->fetch('https://api.github.com/repos/' . self::REPO . '/releases/latest'));
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 200);
        }
        $state = ['checked' => time(), 'latest' => $latest ?? ($this->state()['latest'] ?? null), 'error' => $error];
        $this->store->transaction(function (array &$d) use ($state): void {
            $d = $state;
        });
        return $state;
    }

    /** @return array{version: string, url: string, date: ?string} */
    public static function parse(string $json): array
    {
        $r = json_decode($json, true);
        $tag = is_array($r) ? (string) ($r['tag_name'] ?? '') : '';
        $version = ltrim($tag, 'vV');
        if (!preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version)) {
            throw new \RuntimeException('Unexpected answer from GitHub');
        }
        $url = (string) ($r['html_url'] ?? '');
        if (!str_starts_with($url, 'https://github.com/' . self::REPO . '/')) {
            $url = 'https://github.com/' . self::REPO . '/releases/latest';
        }
        $date = is_string($r['published_at'] ?? null) ? substr($r['published_at'], 0, 10) : null;
        return ['version' => $version, 'url' => $url, 'date' => $date];
    }

    private function fetch(string $url): string
    {
        $ctx = stream_context_create(['http' => [
            'timeout' => 4, 'ignore_errors' => true,
            'header' => "User-Agent: any-mail-mcp-php\r\nAccept: application/vnd.github+json\r\n",
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($body === false || $status !== 200) {
            throw new \RuntimeException($status > 0 ? "GitHub answered $status" : 'GitHub not reachable');
        }
        return $body;
    }
}
