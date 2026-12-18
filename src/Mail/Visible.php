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
 *  - in HTML that is invisible (display:none, font-size 0, text in the color of its background, off-screen, …), by style
 *    attributes or <style> rules,
 *  - in invisible Unicode characters (zero-width, bidi controls, Unicode "tag" characters).
 * This class removes what it recognises of those and reports what it removed, so the AI can tell the user. It does not render
 * the e-mail, so it cannot find every way of hiding text: nothing that must hold may rest on it alone (see SendGuard).
 */
final class Visible
{
    /** Text of at most this size (in pixels) cannot be read. */
    public const TINY = 2.7;
    /** Text this transparent (0 = fully) cannot be seen. */
    public const FAINT = 0.05;
    /** Colors that differ by no more than this in red, green and blue (0–255) look the same. */
    private const SAME_COLOR = 16;
    private const WHITE = [255.0, 255.0, 255.0];
    /** Longest link address written out in full (see writeLinks). */
    private const MAX_LINK = 2000;

    /** Zero-width and formatting characters, bidi controls and Unicode tag characters (invisible ASCII smuggling). */
    private const INVISIBLE = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{00AD}\x{180E}\x{E0000}-\x{E007F}]/u';

    /**
     * @param string $text plain-text part ('' if none)
     * @param string $html HTML part ('' if none)
     * @param ?list<string> $removed if given: receives the hidden texts of the HTML part, each with what it was
     * @param bool $links write the address of each link behind its text, in brackets (for a reader who gets text only)
     * @return array{text: string, warnings: list<string>, invisible: int} invisible: how many invisible characters were taken out
     */
    public static function body(string $text, string $html, ?array &$removed = null, bool $links = false): array
    {
        $warnings = [];
        if ($html !== '') {
            [$visible, $hiddenChars, $unsure] = self::fromHtml($html, $removed, $links);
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
        return ['text' => $visible, 'warnings' => $warnings, 'invisible' => $invisible];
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
     * @param ?list<string> $removed if given: receives the texts that were taken out, each with what it was
     * @param bool $links see body()
     * @return array{0: string, 1: int, 2: bool}
     */
    public static function fromHtml(string $html, ?array &$removed = null, bool $links = false): array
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
            if ($removed !== null && !$n instanceof \DOMComment && self::attached($n) && trim($n->textContent) !== '') {
                $removed[] = '<' . $n->nodeName . '>: ' . trim($n->textContent);
            }
            $n->parentNode?->removeChild($n);
        }
        $hidden = 0;
        $texts = $removed === null ? null : [];
        // Text without a color of its own is black. If not all style rules could be worked out, one of them may give it another.
        $start = ['size' => 16.0, 'hidden' => false, 'color' => $styles->colorsKnown() ? [0.0, 0.0, 0.0, 1.0] : null, 'colorName' => 'black',
            'link' => 'blue', 'background' => self::WHITE, 'backgroundName' => ''];
        // Mail programs also show what follows </html>, which is not inside the document's element here.
        $roots = array_filter(iterator_to_array($doc->childNodes), fn ($n) => $n instanceof DOMElement || $n instanceof \DOMText);
        foreach ($roots as $root) {
            if ($root instanceof DOMElement) {
                self::removeHidden($root, $styles, $start, $hidden, $texts);
            }
        }
        foreach ($texts ?? [] as $t) {
            $removed[] = 'Hidden text: ' . $t;
        }
        [$maybe, $unsure] = $styles->unresolved();
        foreach ($maybe as $el) {
            $unsure = $unsure || (self::attached($el) && self::length($el->textContent) >= 20);
        }
        if ($links) {
            self::writeLinks($doc, $xp);
        }
        $clean = implode('', array_map(fn ($n) => self::attached($n) ? (string) $doc->saveHTML($n) : '', $roots));
        return [Mime::htmlToText($clean), $hidden, $unsure];
    }

    /**
     * Writes the address of each link behind its text, in brackets: "our offer [https://example.com/offer]". In text alone
     * nothing else shows where a link leads, and the text of a link may name another place than its address.
     */
    private static function writeLinks(DOMDocument $doc, DOMXPath $xp): void
    {
        $same = fn (string $s) => strtolower(Mime::bareLink((string) preg_replace('/\s+/', '', $s)));
        foreach (iterator_to_array($xp->query('//a[@href]') ?: []) as $a) {
            // As a mail program reads it: line breaks and tabs do not count.
            $href = (string) preg_replace('/[\x00-\x1f]+/', '', trim($a->getAttribute('href')));
            // Only for a link the reader sees: one that shows no text (any more, hidden parts are gone by now) would
            // bring its address to the AI alone, and an address can be written to read like a sentence.
            $shown = preg_match('/[^\s\x{00A0}]/u', self::cleanText($a->textContent)[0]) === 1;
            if ($href === '' || $href[0] === '#' || !$shown || !self::attached($a) || $same($href) === $same($a->textContent)) {
                continue; // nothing to add: a jump inside the e-mail, or the text is the address
            }
            // As an address and nothing else: spaces of any kind, brackets and whatever else is no character of an
            // address are encoded, so that it neither reads as text nor ends the bracket early.
            $url = (string) preg_replace_callback('/[^A-Za-z0-9\-._~:\/?#@!$&\'()*+,;=%]/', fn (array $m) => rawurlencode($m[0]), $href);
            $url = mb_strlen($url) > self::MAX_LINK ? mb_substr($url, 0, self::MAX_LINK) . '…' : $url;
            $a->parentNode?->insertBefore($doc->createTextNode(' [' . $url . ']'), $a->nextSibling);
        }
    }

    /**
     * Removes what cannot be seen from an element. Some styles hide an element with all it contains; size, visibility and
     * color are only handed down, and an element inside may set them again (newsletters do: font-size:0 around, 13px inside).
     * @param array{size: float, hidden: bool, color: ?array, colorName: string, link: string, background: ?array, backgroundName: string} $in
     *        handed down from the parent element; color and background are null when they cannot be worked out (e.g. a picture behind the text)
     */
    private static function removeHidden(DOMElement $el, Styles $styles, array $in, int &$hidden, ?array &$texts): void
    {
        $css = $styles->of($el);
        if (self::hidesAll($css) || ($el->hasAttribute('hidden') && !isset($css['display']))) {
            $hidden += self::length($el->textContent);
            if ($texts !== null && trim($el->textContent) !== '') {
                $texts[] = trim($el->textContent);
            }
            $el->parentNode?->removeChild($el);
            return;
        }
        $in['size'] = Styles::px($css['font-size'] ?? 'inherit', $in['size']) ?? $in['size'];
        $in['hidden'] = match ($css['visibility'] ?? 'inherit') {
            'hidden', 'collapse' => true,
            'visible', 'initial' => false,
            default => $in['hidden'],
        };
        $attribute = ['font' => 'color', 'body' => 'text'][$el->nodeName] ?? null; // <font color>, and <body text link> for the whole e-mail
        $color = $css['color'] ?? ($attribute !== null ? strtolower(trim($el->getAttribute($attribute))) : '');
        if ($el->nodeName === 'body' && $el->hasAttribute('link')) {
            $in['link'] = strtolower(trim($el->getAttribute('link')));
        }
        if ($color === '' && $el->nodeName === 'a' && $el->hasAttribute('href')) {
            $color = $in['link']; // links have their own color
        }
        if (!in_array($color, ['', 'inherit', 'unset', 'currentcolor'], true)) {
            $in['color'] = Styles::rgba($color);
            $in['colorName'] = $color;
        }
        $background = $css['background-color'] ?? strtolower(trim($el->getAttribute('bgcolor')));
        if ($el->hasAttribute('background') || !in_array($css['background-image'] ?? 'none', ['none', 'initial', 'inherit', 'unset'], true)) {
            $in['background'] = null;
            $in['backgroundName'] = '';
        } elseif (!in_array($background, ['', 'transparent', 'inherit', 'unset', 'initial', 'revert'], true)) {
            $in['background'] = self::over(Styles::rgba($background), $in['background']);
            $in['backgroundName'] = $background;
        }
        $invisible = $in['hidden'] || $in['size'] <= self::TINY || self::sameColor($in);
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                self::removeHidden($child, $styles, $in, $hidden, $texts);
            } elseif ($invisible && trim((string) $child->nodeValue) !== '') {
                $hidden += self::length((string) $child->nodeValue);
                if ($texts !== null) {
                    $texts[] = trim((string) $child->nodeValue);
                }
                $el->removeChild($child);
            }
        }
    }

    /** A color as it looks on a background: both mixed, where it is partly transparent. Null if either is not known. */
    private static function over(?array $color, ?array $background): ?array
    {
        if ($color === null || ($background === null && $color[3] < 1)) {
            return null;
        }
        $a = max(0.0, min(1.0, $color[3]));
        return array_map(fn (int $i) => $color[$i] * $a + ($background[$i] ?? 0.0) * (1 - $a), [0, 1, 2]);
    }

    /** Whether text cannot be told from what is behind it: white on white, the same color twice, or transparent. */
    private static function sameColor(array $in): bool
    {
        if ($in['color'] === null) {
            return $in['colorName'] === $in['backgroundName']; // unknown kinds of values: the same twice is still the same
        }
        if ($in['color'][3] <= self::FAINT) {
            return true;
        }
        if ($in['background'] === null) {
            return false;
        }
        $seen = self::over($in['color'], $in['background']);
        return max(array_map(fn (int $i) => abs($seen[$i] - $in['background'][$i]), [0, 1, 2])) <= self::SAME_COLOR;
    }

    /** Whether these styles hide an element including everything in it. @param array<string, string> $css see Styles::of() */
    public static function hidesAll(array $css): bool
    {
        // Nothing fits into a box of two pixels, and 100 pixels (or 100 %) to the left or top is usually outside of what is shown.
        $zero = fn (string $k) => ($n = Styles::length($css[$k] ?? 'auto')) !== null && $n >= 0 && $n <= (str_ends_with($css[$k], '%') ? 0 : 2);
        $away = fn (string $k) => ($n = Styles::length($css[$k] ?? '')) !== null && $n <= -100;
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
