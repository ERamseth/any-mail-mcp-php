<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * Renders plain-PHP templates from templates/. Inside a template every variable passed in is
 * available, plus $e (HTML escape) and $view (to render partials). Templates only print.
 */
final class View
{
    private static ?string $dir = null;

    public static function render(string $template, array $vars = []): string
    {
        $file = (self::$dir ??= dirname(__DIR__) . '/templates') . '/' . $template . '.php';
        if (!preg_match('~^[a-z0-9/-]+$~', $template) || !is_file($file)) {
            throw new \LogicException('Unknown template ' . $template);
        }
        $vars['e'] = static fn (mixed $s): string => Http::e((string) $s);
        $vars['view'] = static fn (string $t, array $v = []): string => self::render($t, $v);
        $vars['ago'] = static fn (?int $t, string $dateFormat = 'M j'): string => self::ago($t, $dateFormat);
        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                require $__file;
            })($file, $vars);
            return (string) ob_get_clean();
        } catch (\Throwable $t) {
            ob_end_clean();
            throw $t;
        }
    }

    /** "just now", "5 min ago", "3 h ago", else the date; "never" for null. */
    private static function ago(?int $t, string $dateFormat): string
    {
        if ($t === null) {
            return 'never';
        }
        $d = time() - $t;
        return match (true) {
            $d < 90 => 'just now',
            $d < 3600 => round($d / 60) . ' min ago',
            $d < 86400 => round($d / 3600) . ' h ago',
            default => date($dateFormat, $t),
        };
    }
}
