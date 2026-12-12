<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/**
 * Encrypts stored mail passwords with libsodium (XSalsa20-Poly1305). The key lives in its own
 * file (data/secret.key.php), so a leaked config.php or backup of it alone does not reveal
 * passwords. Values look like "enc:v1:<base64>". Without ext-sodium values stay plain text.
 */
final class Crypto
{
    private const PREFIX = 'enc:v1:';

    public function __construct(private readonly string $dataDir)
    {
    }

    public static function available(): bool
    {
        return function_exists('sodium_crypto_secretbox');
    }

    public function encrypt(string $plain): string
    {
        if ($plain === '' || !self::available()) {
            return $plain;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    public function decrypt(string $value): string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            return $value;
        }
        if (!self::available()) {
            throw new RuntimeException('Stored password is encrypted but ext-sodium is missing');
        }
        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Stored password is damaged');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );
        if ($plain === false) {
            throw new RuntimeException('Stored password cannot be decrypted (secret.key.php changed?)');
        }
        return $plain;
    }

    private function key(): string
    {
        static $cache = [];
        $file = $this->dataDir . '/secret.key.php';
        if (isset($cache[$file])) {
            return $cache[$file];
        }
        if (is_file($file)) {
            $hex = (static fn (string $f) => require $f)($file);
            $key = is_string($hex) ? hex2bin($hex) : false;
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('secret.key.php is invalid');
            }
        } else {
            $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            Config::atomicWrite($file, "<?php\n// Encryption key for stored mail passwords. Keep it secret; losing it means re-entering passwords.\nreturn '" . bin2hex($key) . "';\n");
        }
        return $cache[$file] = $key;
    }
}
