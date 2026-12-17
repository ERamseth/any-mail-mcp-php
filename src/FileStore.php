<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/**
 * Small JSON key/value store in one file, guarded by "<?php exit; ?>" so the file reveals nothing
 * when requested over HTTP. Every change is an exclusive, locked read-modify-write transaction
 * (the lock is a separate "<file>.lock"); read() is for reading only. The file is only rewritten when the data changed, and
 * then replaced as a whole (temp file + rename), so a failed write never leaves half a file.
 */
final class FileStore
{
    private const GUARD = "<?php exit; ?>\n";

    public function __construct(private readonly string $file)
    {
    }

    /**
     * @template T
     * @param callable(array &$data): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Storage directory unavailable');
        }
        return self::locked($this->file, function () use ($fn): mixed {
            $stored = is_file($this->file) ? (string) file_get_contents($this->file) : '';
            $data = self::decode($stored);
            $result = $fn($data);
            // Text that is not UTF-8 (from a mail header, say) is stored with replacement characters rather than failing.
            $out = self::GUARD . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($out !== $stored && ($stored !== '' || $data !== [])) { // else nothing changed
                Config::atomicWrite($this->file, $out);
            }
            return $result;
        });
    }

    /**
     * Runs $fn while holding the exclusive lock "<file>.lock" and returns its result.
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function locked(string $file, callable $fn): mixed
    {
        $h = fopen($file . '.lock', 'c');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new RuntimeException('Cannot lock ' . basename($file));
        }
        try {
            return $fn();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /**
     * The stored data, for reading only. Takes no lock: a write replaces the file in one step,
     * so a reader sees either the old or the new data, never half of it.
     */
    public function read(): array
    {
        return self::decode(is_file($this->file) ? (string) @file_get_contents($this->file) : '');
    }

    private static function decode(string $stored): array
    {
        $raw = str_starts_with($stored, self::GUARD) ? substr($stored, strlen(self::GUARD)) : $stored;
        return trim($raw) === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Removes the store; false if it was not there (or another request removed it first). */
    public function delete(): bool
    {
        $ok = @unlink($this->file);
        @unlink($this->file . '.lock');
        return $ok;
    }
}
