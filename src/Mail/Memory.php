<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

/** Raises PHP's memory limit for work with large files, where the hosting allows it. */
final class Memory
{
    public static function raise(int $need): void
    {
        $lim = (string) ini_get('memory_limit');
        if ($lim === '-1') {
            return;
        }
        $bytes = (int) $lim * match (strtoupper(substr($lim, -1))) { 'G' => 1 << 30, 'M' => 1 << 20, 'K' => 1 << 10, default => 1 };
        if ($bytes < $need) {
            @ini_set('memory_limit', (string) $need);
        }
    }
}
