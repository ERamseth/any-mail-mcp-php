<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\UserError;
use RuntimeException;
use Throwable;

final class SmtpRejected extends RuntimeException
{
    public function __construct(public readonly int $smtpCode, string $line = '')
    {
        $hint = match (true) {
            $smtpCode === 421 => 'Service unavailable',
            in_array($smtpCode, [450, 451, 452], true) => 'Temporary server or mailbox failure',
            $smtpCode === 530 => 'Authentication or TLS required',
            in_array($smtpCode, [534, 535], true) => 'Authentication rejected; check username and password',
            in_array($smtpCode, [550, 551, 553], true) => 'Address, relay or mail policy rejected',
            $smtpCode === 552 => 'Message size or storage limit exceeded',
            $smtpCode === 554 => 'Transaction rejected by server policy',
            default => 'Unexpected SMTP response',
        };
        $detail = trim(preg_replace('/\s+/', ' ', substr($line, 4, 160)) ?? '');
        parent::__construct($hint . ' (SMTP ' . $smtpCode . ($detail !== '' ? ': ' . $detail : '') . ')');
    }
}

/**
 * Minimal SMTP submission client with precise error stages. A message counts as sent only after
 * the server answered 250 to the end of DATA; failures while writing DATA are reported as
 * "unknown" so callers do not resend blindly.
 */
final class Smtp
{
    /** @var resource|null */
    private $s = null;

    /**
     * @param array $server [host, port, encryption: ssl|starttls|none, username, password, validate_cert]
     * @return array result with sent, delivery_status, error_stage, smtp_code, error ...
     */
    public static function send(array $server, string $from, array $recipients, string $message): array
    {
        $c = new self();
        $stage = 'validation';
        $result = ['sent' => false, 'recipients' => $recipients];
        try {
            $host = $server['host'];
            $port = (int) $server['port'];
            if (!preg_match('/^[a-z0-9.-]+$/i', $host) || $port < 1 || $port > 65535) {
                throw new UserError('Invalid SMTP host or port for this account');
            }
            if ($recipients === []) {
                throw new UserError('No recipients');
            }
            $result += ['smtp_host' => $host, 'smtp_port' => $port];
            $stage = 'connection';
            $c->open($host, $port, $server['encryption'], (bool) $server['validate_cert']);
            $stage = 'greeting';
            $c->expect([220]);
            $stage = 'ehlo';
            $helo = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
            $ehlo = $c->cmd('EHLO ' . $helo, [250]);
            if ($server['encryption'] === 'starttls') {
                $stage = 'starttls';
                $c->cmd('STARTTLS', [220]);
                $c->enableTls((bool) $server['validate_cert']);
                $ehlo = $c->cmd('EHLO ' . $helo, [250]);
            }
            if ($server['username'] !== '') {
                $stage = 'authentication';
                if (preg_match('/^250[ -]AUTH[ =].*\bPLAIN\b/mi', $ehlo)) {
                    $c->cmd('AUTH PLAIN ' . base64_encode("\0" . $server['username'] . "\0" . $server['password']), [235]);
                } else {
                    $c->cmd('AUTH LOGIN', [334]);
                    $c->cmd(base64_encode($server['username']), [334]);
                    $c->cmd(base64_encode($server['password']), [235]);
                }
            }
            $stage = 'sender';
            $c->cmd('MAIL FROM:<' . Mime::address($from) . '>', [250]);
            $stage = 'recipient';
            foreach ($recipients as $r) {
                $result['current_recipient'] = $r;
                $c->cmd('RCPT TO:<' . Mime::address($r) . '>', [250, 251]);
            }
            unset($result['current_recipient']);
            $stage = 'data_command';
            $c->cmd('DATA', [354]);
            $stage = 'data_write';
            $c->write(rtrim(preg_replace('/(?m)^\./', '..', $message) ?? $message, "\r\n") . "\r\n.\r\n");
            $stage = 'data_response';
            $c->expect([250]);
            try {
                $c->cmd('QUIT', [221]);
            } catch (Throwable) {
            }
        } catch (Throwable $e) {
            $code = $e instanceof SmtpRejected ? $e->smtpCode : null;
            $unknown = in_array($stage, ['data_write', 'data_response'], true) && !($code !== null && $code >= 400);
            return $result + [
                'sent' => $unknown ? null : false,
                'delivery_status' => $unknown ? 'unknown' : 'not_accepted',
                'error_stage' => $stage,
                'smtp_code' => $code,
                'error' => ($e instanceof RuntimeException) ? $e->getMessage() : 'Unexpected internal error',
                'retry_guidance' => $unknown ? 'Do not resend automatically; check the recipient mailbox or Sent folder first.'
                    : 'Correct the reported issue before retrying.',
            ];
        } finally {
            $c->close();
        }
        return ['sent' => true, 'delivery_status' => 'accepted_by_smtp'] + $result;
    }

    /** Connects and authenticates only (setup/admin connection test). */
    public static function test(array $server, string $from): array
    {
        $c = new self();
        try {
            $c->open($server['host'], (int) $server['port'], $server['encryption'], (bool) $server['validate_cert']);
            $c->expect([220]);
            $helo = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
            $ehlo = $c->cmd('EHLO ' . $helo, [250]);
            if ($server['encryption'] === 'starttls') {
                $c->cmd('STARTTLS', [220]);
                $c->enableTls((bool) $server['validate_cert']);
                $ehlo = $c->cmd('EHLO ' . $helo, [250]);
            }
            if ($server['username'] !== '') {
                if (preg_match('/^250[ -]AUTH[ =].*\bPLAIN\b/mi', $ehlo)) {
                    $c->cmd('AUTH PLAIN ' . base64_encode("\0" . $server['username'] . "\0" . $server['password']), [235]);
                } else {
                    $c->cmd('AUTH LOGIN', [334]);
                    $c->cmd(base64_encode($server['username']), [334]);
                    $c->cmd(base64_encode($server['password']), [235]);
                }
            }
            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            $c->close();
        }
    }

    private function open(string $host, int $port, string $encryption, bool $validate): void
    {
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $validate, 'verify_peer_name' => $validate, 'allow_self_signed' => !$validate, 'peer_name' => $host,
        ]]);
        $s = @stream_socket_client(($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            throw new RuntimeException('Cannot connect to ' . $host . ':' . $port . ' (' . trim((string) $errstr) . '); check host, port, firewall and certificate');
        }
        stream_set_timeout($s, 20);
        $this->s = $s;
    }

    private function enableTls(bool $validate): void
    {
        if (!@stream_socket_enable_crypto($this->s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            throw new RuntimeException('TLS negotiation failed' . ($validate ? '; the certificate may not match the host name' : ''));
        }
    }

    private function line(): string
    {
        $out = '';
        do {
            $l = fgets($this->s, 8192);
            if ($l === false) {
                $m = stream_get_meta_data($this->s);
                throw new RuntimeException(!empty($m['timed_out']) ? 'SMTP response timed out' : 'SMTP connection closed unexpectedly');
            }
            $out .= $l;
        } while (strlen($l) > 3 && $l[3] === '-');
        return $out;
    }

    private function expect(array $codes): string
    {
        $l = $this->line();
        $code = (int) substr($l, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new SmtpRejected($code, $l);
        }
        return $l;
    }

    private function cmd(string $cmd, array $codes): string
    {
        $this->write($cmd . "\r\n");
        return $this->expect($codes);
    }

    private function write(string $data): void
    {
        for ($i = 0, $n = strlen($data); $i < $n;) {
            $w = @fwrite($this->s, substr($data, $i, 65536));
            if ($w === false || $w === 0) {
                throw new RuntimeException('SMTP write failed');
            }
            $i += $w;
        }
    }

    private function close(): void
    {
        if (is_resource($this->s)) {
            fclose($this->s);
        }
        $this->s = null;
    }
}
