<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use ZBateson\MailMimeParser\Message\IMessagePart;
use ZBateson\MailMimeParser\Message\IMultiPart;

/**
 * The text of an e-mail that has more than one text part: mail programs show them all, one after the other
 * (e.g. Apple Mail splits the text around a picture), except in multipart/alternative, where they show one.
 */
final class BodyText
{
    /**
     * Joins the texts of the parts of one multipart.
     * @param list<array{text: ?string, html: ?string}> $parts in order; null = the part has no such version
     * @return array{text: ?string, html: ?string}
     */
    public static function join(string $subtype, array $parts): array
    {
        $parts = array_values(array_filter($parts, fn ($p) => $p['text'] !== null || $p['html'] !== null));
        if (count($parts) < 2) {
            return $parts[0] ?? ['text' => null, 'html' => null];
        }
        $of = fn (string $k) => array_values(array_filter(array_column($parts, $k), fn ($v) => $v !== null));
        if (strtolower($subtype) === 'alternative') {
            $html = $of('html');
            return ['text' => $of('text')[0] ?? null, 'html' => $html !== [] ? end($html) : null]; // the last one is the preferred one
        }
        return [
            'text' => $of('text') !== [] ? implode("\n", $of('text')) : null,
            'html' => $of('html') !== [] ? implode("\n", array_map(
                fn ($p) => $p['html'] !== null ? self::fragment($p['html']) : '<div>' . Mime::textToHtml((string) $p['text']) . '</div>',
                $parts,
            )) : null,
        ];
    }

    /** The text and HTML of a parsed e-mail ('' if there is none). @return array{text: string, html: string} */
    public static function ofMessage(IMessagePart $message): array
    {
        $b = self::ofPart($message);
        return ['text' => (string) $b['text'], 'html' => (string) $b['html']];
    }

    /** @return array{text: ?string, html: ?string} */
    private static function ofPart(IMessagePart $p): array
    {
        $none = ['text' => null, 'html' => null];
        if (strcasecmp((string) $p->getContentDisposition(), 'attachment') === 0) {
            return $none;
        }
        $type = strtolower($p->getContentType());
        if ($p instanceof IMultiPart && $p->getChildCount() > 0) {
            return self::join(substr((string) strrchr($type, '/'), 1), array_map(self::ofPart(...), $p->getChildParts()));
        }
        return match ($type) {
            'text/plain' => ['text' => (string) $p->getContent()] + $none,
            'text/html' => ['html' => (string) $p->getContent()] + $none,
            default => $none,
        };
    }

    /** A complete HTML page as a piece that can stand next to others: its body as a <div>, with its style rules. */
    private static function fragment(string $html): string
    {
        $attributes = '((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)';
        $styles = '';
        if (preg_match('~<body\b' . $attributes . '>~i', $html, $m, PREG_OFFSET_CAPTURE)) {
            preg_match_all('~<style\b.*?</style\s*>~is', substr($html, 0, $m[0][1]), $s);
            $styles = implode('', $s[0]);
            $html = '<div' . $m[1][0] . '>' . substr($html, $m[0][1] + strlen($m[0][0])) . '</div>';
        }
        return $styles . (preg_replace('~<!doctype[^>]*>|</?(html|head|body)\b' . $attributes . '>~i', '', $html) ?? $html);
    }
}
