<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * What a person actually sees of an e-mail – the AI gets the same, nothing more.
 *
 * Hidden instructions ("prompt injection") usually hide where a reader cannot see them:
 *  - in the plain-text version, which mail apps don't show when there is an HTML version,
 *  - in HTML that is invisible (display:none, font-size 0, white on white, off-screen, …), by style attributes or <style> rules,
 *  - in invisible Unicode characters (zero-width, bidi controls, Unicode "tag" characters).
 * This class removes those and reports what it removed, so the AI can tell the user.
 */
final class Visible
{
    /** Text of at most this size (in pixels) cannot be read. */
    public const TINY = 2.7;

    /** Zero-width and formatting characters, bidi controls and Unicode tag characters (invisible ASCII smuggling). */
    private const INVISIBLE = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{00AD}\x{180E}\x{E0000}-\x{E007F}]/u';

    /**
     * @param string $text plain-text part ('' if none)
     * @param string $html HTML part ('' if none)
     * @return array{text: string, warnings: list<string>}
     */
    public static function body(string $text, string $html): array
    {
        $warnings = [];
        if ($html !== '') {
            [$visible, $hiddenChars, $unsure] = self::fromHtml($html);
            if ($hiddenChars >= 20) {
                $warnings[] = sprintf('%d characters of invisible text were removed from this e-mail (hidden with styles). Newsletters use this for preview text, but it is also used to hide instructions for AI.', $hiddenChars);
            }
            if ($unsure) {
                $warnings[] = 'This e-mail has style rules that could not be checked. Some of the text given here may be hidden from the reader.';
            }
            if ($text !== '' && self::extraWords($text, $visible) >= 15) {
                $warnings[] = 'The plain-text version of this e-mail contains text that is not shown to the reader. Only the visible version is given here.';
            }
        } else {
            $visible = $text;
        }
        [$visible, $invisible] = self::cleanText($visible);
        if ($invisible > 0) {
            $warnings[] = sprintf('%d invisible characters were removed (zero-width or hidden Unicode characters).', $invisible);
        }
        return ['text' => $visible, 'warnings' => $warnings];
    }

    /** @return array{0: string, 1: int} text without invisible characters, number removed */
    public static function cleanText(string $s): array
    {
        $n = 0;
        $out = preg_replace(self::INVISIBLE, '', $s, -1, $n);
        return [$out ?? $s, $n];
    }

    /**
     * cleanText() for every string in a value (e.g. an invitation's fields); adds the number removed to $removed.
     */
    public static function cleanAll(mixed $v, int &$removed): mixed
    {
        if (is_string($v)) {
            [$v, $n] = self::cleanText($v);
            $removed += $n;
        } elseif (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::cleanAll($x, $removed);
            }
        }
        return $v;
    }

    /**
     * Visible text of an HTML body, how many characters were hidden, and whether there may be more hidden text
     * (style rules that could not be worked out).
     * @return array{0: string, 1: int, 2: bool}
     */
    public static function fromHtml(string $html): array
    {
        if (!class_exists(DOMDocument::class)) {
            return [Mime::htmlToText($html), 0, false];
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null) {
            return [Mime::htmlToText($html), 0, false];
        }
        $styles = new Styles($doc);
        $xp = new DOMXPath($doc);
        foreach (iterator_to_array($xp->query('//head|//script|//style|//template|//title|//comment()') ?: []) as $n) {
            $n->parentNode?->removeChild($n);
        }
        $hidden = 0;
        self::removeHidden($doc->documentElement, $styles, ['size' => 16.0, 'hidden' => false, 'color' => 'other', 'background' => null], $hidden);
        [$maybe, $unsure] = $styles->unresolved();
        foreach ($maybe as $el) {
            $unsure = $unsure || (self::attached($el) && self::length($el->textContent) >= 20);
        }
        if ($doc->documentElement === null) {
            return ['', $hidden, $unsure];
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        $clean = $body !== null ? $doc->saveHTML($body) : $doc->saveHTML();
        return [Mime::htmlToText((string) $clean), $hidden, $unsure];
    }

    /**
     * Removes what cannot be seen from an element. Some styles hide an element with all it contains; size, visibility and
     * color are only handed down, and an element inside may set them again (newsletters do: font-size:0 around, 13px inside).
     * @param array{size: float, hidden: bool, color: string, background: ?string} $in handed down from the parent element
     */
    private static function removeHidden(DOMElement $el, Styles $styles, array $in, int &$hidden): void
    {
        $css = $styles->of($el);
        if (self::hidesAll($css) || ($el->hasAttribute('hidden') && !isset($css['display']))) {
            $hidden += self::length($el->textContent);
            $el->parentNode?->removeChild($el);
            return;
        }
        $in['size'] = Styles::px($css['font-size'] ?? 'inherit', $in['size']) ?? $in['size'];
        $in['hidden'] = match ($css['visibility'] ?? 'inherit') {
            'hidden', 'collapse' => true,
            'visible', 'initial' => false,
            default => $in['hidden'],
        };
        $color = $css['color'] ?? strtolower($el->nodeName === 'font' ? trim($el->getAttribute('color')) : '');
        if ($color === '' && $el->nodeName === 'a' && $el->hasAttribute('href')) {
            $color = 'blue'; // links have their own color
        }
        if (!in_array($color, ['', 'inherit', 'unset', 'currentcolor'], true)) {
            $in['color'] = Styles::color($color);
        }
        $background = Styles::color($css['background-color'] ?? (strtolower(trim($el->getAttribute('bgcolor'))) ?: 'transparent'));
        if ($el->hasAttribute('background') || !in_array($css['background-image'] ?? 'none', ['none', 'initial', 'inherit', 'unset'], true)) {
            $background = 'other';
        }
        $in['background'] = $background !== 'clear' ? $background : $in['background'];

        $invisible = $in['hidden'] || $in['size'] <= self::TINY || $in['color'] === 'clear'
            || ($in['color'] === 'white' && $in['background'] !== 'other'); // mail is shown on white unless it says otherwise
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                self::removeHidden($child, $styles, $in, $hidden);
            } elseif ($invisible && trim((string) $child->nodeValue) !== '') {
                $hidden += self::length((string) $child->nodeValue);
                $el->removeChild($child);
            }
        }
    }

    /** Whether these styles hide an element including everything in it. @param array<string, string> $css see Styles::of() */
    public static function hidesAll(array $css): bool
    {
        $zero = fn (string $k) => preg_match('/^0*\.?0*(px|pt|em|rem|%)?$/D', $css[$k] ?? 'auto') === 1;
        $away = fn (string $k) => preg_match('/^-\d{3,}/', $css[$k] ?? '') === 1;
        return ($css['display'] ?? '') === 'none'
            || ($css['mso-hide'] ?? '') === 'all'
            || preg_match('/^[\d.]+$/D', $css['opacity'] ?? '') && (float) $css['opacity'] < 0.1
            || preg_match('/^[\d.]+%$/D', $css['opacity'] ?? '') && (float) $css['opacity'] < 10
            || in_array($css['overflow'] ?? '', ['hidden', 'clip'], true) && ($zero('height') || $zero('max-height') || $zero('width') || $zero('max-width'))
            || $away('text-indent') || $away('left') || $away('top') || $away('margin-left')
            || preg_match('/^rect\(\s*0/', $css['clip'] ?? '')
            || preg_match('/^(inset\(\s*(100|[5-9]\d)%|circle\(\s*0)/', $css['clip-path'] ?? '')
            || preg_match('/\bscale[xy]?\(\s*0(\.0+)?\s*[,)]|\btranslate[xy]?\([^)]*-\d{4,}px/', $css['transform'] ?? '');
    }

    private static function attached(DOMNode $n): bool
    {
        while ($n->parentNode !== null) {
            $n = $n->parentNode;
        }
        return $n instanceof DOMDocument;
    }

    /** Characters of a text as a reader would count them: line breaks and indentation in the HTML do not. */
    private static function length(string $s): int
    {
        return mb_strlen(trim(preg_replace('/\s+/u', ' ', $s) ?? ''));
    }

    /** Number of distinct words (4+ letters) in $text that never appear in $visible. */
    private static function extraWords(string $text, string $visible): int
    {
        $words = fn (string $s) => array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $text = preg_replace(['~https?://\S+~i', '~\S+@\S+~', '~\[[^\]]{0,200}\]~'], ' ', $text) ?? $text; // links, addresses, [image: …]
        $seen = array_flip($words($visible));
        $extra = array_filter($words($text), fn ($w) => mb_strlen($w) >= 4 && !isset($seen[$w]) && !preg_match('/^(https?|www|mailto)/', $w));
        return count($extra);
    }

    /** Wraps third-party content in markers the sender cannot forge (random per call). */
    public static function wrap(string $content, string $marker): string
    {
        return '[email-content ' . $marker . "]\n" . $content . "\n[/email-content " . $marker . ']';
    }
}
