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
}
