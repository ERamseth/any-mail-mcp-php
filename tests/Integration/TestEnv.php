<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\Mail\Imap;
use DirectoryTree\ImapEngine\Mailbox;
use PHPUnit\Framework\TestCase;

/** Temporary installation pointing at the GreenMail test server (accounts alice and bob). */
final class TestEnv
{
    public const HOST = '127.0.0.1';

    public static function available(): bool
    {
        $s = @fsockopen(self::HOST, 3993, $e, $m, 1);
        if ($s) {
            fclose($s);
            return true;
        }
        return false;
    }

    public static function skipUnlessAvailable(TestCase $t): void
    {
        if (!self::available()) {
            $t->markTestSkipped('GreenMail is not running on ' . self::HOST . ':3993 (see phpunit.xml.dist)');
        }
    }

    public static function dataDir(): string
    {
        $dir = sys_get_temp_dir() . '/amm-test-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        return $dir;
    }

    /**
     * Writes config + key into $dataDir and returns the loaded Config. Unlike a fresh installation, the mailboxes are
     * not text-only and apps on this computer may sign in: most tests need both, and those of the defaults say so.
     */
    public static function install(string $dataDir, array $permissions = ['send' => true, 'move' => true, 'delete' => true, 'folders' => true]): Config
    {
        putenv('ANY_MAIL_MCP_DATA=' . $dataDir);
        $cfg = Config::load(dirname(__DIR__, 2));
        $crypto = new Crypto($dataDir);
        $accounts = [];
        foreach (['alice', 'bob'] as $u) {
            $server = fn (int $port) => ['host' => self::HOST, 'port' => $port, 'encryption' => 'ssl', 'username' => "$u@example.test",
                'password' => $crypto->encrypt('secret'), 'validate_cert' => false];
            $accounts["$u@example.test"] = ['name' => ucfirst($u) . ' Test', 'language' => $u === 'alice' ? 'de' : 'en',
                'imap' => $server(3993), 'smtp' => $server(3465), 'permissions' => $permissions, 'save_sent' => true, 'plain_text' => false];
        }
        $cfg->set('admin_password_hash', password_hash('correct horse battery', PASSWORD_DEFAULT));
        $cfg->set('accounts', $accounts);
        $cfg->set('oauth_redirect_hosts', ['claude.ai', 'claude.com', 'chatgpt.com', 'localhost', '127.0.0.1']);
        $cfg->save();
        return $cfg;
    }

    /** Stores a raw message directly on the server (as another mail program would); returns its UID. */
    public static function append(string $user, string $folder, string $raw, array $flags = []): int
    {
        $mb = new Mailbox(['host' => self::HOST, 'port' => 3993, 'encryption' => 'ssl', 'validate_cert' => false,
            'username' => "$user@example.test", 'password' => 'secret']);
        $uid = $mb->folders()->find($folder)->messages()->append($raw, $flags);
        $mb->disconnect();
        return $uid;
    }

    /**
     * append() for many messages over one connection; the folder is created if it is missing.
     * @param list<string> $raws
     * @return list<int> their UIDs
     */
    public static function appendMany(string $user, string $folder, array $raws): array
    {
        $mb = new Mailbox(['host' => self::HOST, 'port' => 3993, 'encryption' => 'ssl', 'validate_cert' => false,
            'username' => "$user@example.test", 'password' => 'secret']);
        $messages = $mb->folders()->firstOrCreate($folder)->messages();
        $uids = array_map(fn (string $raw) => $messages->append($raw), $raws);
        $mb->disconnect();
        return $uids;
    }

    /** Creates Sent/Drafts/Trash and empties all folders of a user. */
    public static function resetMailbox(string $user): void
    {
        $mb = new Mailbox(['host' => self::HOST, 'port' => 3993, 'encryption' => 'ssl', 'validate_cert' => false,
            'username' => "$user@example.test", 'password' => 'secret']);
        // System folders are emptied, not deleted (GreenMail 2.1 can crash deleting folders other sessions selected).
        $keep = ['INBOX', 'Sent', 'Drafts', 'Trash'];
        foreach ($mb->folders()->get() as $f) {
            if (!in_array($f->path(), $keep, true)) {
                $f->delete();
            }
        }
        foreach ($keep as $name) {
            $f = $mb->folders()->firstOrCreate($name);
            $uids = $f->messages()->uids()->all();
            if ($uids !== []) {
                $mb->connection()->store(['\\Deleted'], $uids, mode: '+');
                $f->expunge();
            }
        }
        $mb->disconnect();
    }

    public static function rmrf(string $dir): void
    {
        foreach (glob($dir . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) {
            is_dir($f) ? self::rmrf($f) : unlink($f);
        }
        @rmdir($dir);
    }

    /** Polls until a message matching the subject shows up (SMTP delivery is asynchronous). */
    public static function waitFor(Imap $im, string $folder, string $subject, int $tries = 30): array
    {
        for ($i = 0; $i < $tries; $i++) {
            $uids = $im->search($folder, ['subject' => $subject]);
            if ($uids !== []) {
                return $uids;
            }
            usleep(200_000);
        }
        return [];
    }
}
