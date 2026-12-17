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
 *  - in HTML that is invisible (display:none, font-size 0, white on white, off-screen, …),
 *  - in invisible Unicode characters (zero-width, bidi controls, Unicode "tag" characters).
 * This class removes those and reports what it removed, so the AI can tell the user.
 */
final class Visible
{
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
            [$visible, $hiddenChars] = self::fromHtml($html);
            if ($hiddenChars >= 20) {
                $warnings[] = sprintf('%d characters of invisible text were removed from this e-mail (hidden with styles). Newsletters use this for preview text, but it is also used to hide instructions for AI.', $hiddenChars);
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
     * Visible text of an HTML body and how many characters were hidden.
     * @return array{0: string, 1: int}
     */
    public static function fromHtml(string $html): array
    {
        if (!class_exists(DOMDocument::class)) {
            return [Mime::htmlToText($html), 0];
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return [Mime::htmlToText($html), 0];
        }
        $hidden = 0;
        $xp = new DOMXPath($doc);
        foreach (iterator_to_array($xp->query('//head|//script|//style|//template|//title') ?: []) as $n) {
            $n->parentNode?->removeChild($n);
        }
        foreach (iterator_to_array($xp->query('//comment()') ?: []) as $n) {
            $n->parentNode?->removeChild($n);
        }
        $remove = [];
        foreach ($xp->query('//body//*') ?: [] as $el) {
            if ($el instanceof DOMElement && self::isHidden($el)) {
                $remove[] = $el;
            }
        }
        foreach ($remove as $el) {
            if ($el->parentNode === null || !self::attached($el)) {
                continue; // inside an element that was removed already
            }
            $hidden += mb_strlen(trim(preg_replace('/\s+/u', ' ', $el->textContent) ?? ''));
            $el->parentNode->removeChild($el);
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        $clean = $body !== null ? $doc->saveHTML($body) : $doc->saveHTML();
        return [Mime::htmlToText((string) $clean), $hidden];
    }

    private static function attached(DOMNode $n): bool
    {
        while ($n->parentNode !== null) {
            $n = $n->parentNode;
        }
        return $n instanceof DOMDocument;
    }

    private static function isHidden(DOMElement $el): bool
    {
        if ($el->hasAttribute('hidden')) {
            return true;
        }
        $style = strtolower(preg_replace('/\s+/', '', $el->getAttribute('style')) ?? '');
        if ($style === '') {
            return false;
        }
        if (preg_match('/(^|;)(display:none|visibility:hidden|mso-hide:all|clip:rect\(0)/', $style)
            || preg_match('/(^|;)opacity:0?(\.0\d*)?(;|$|!)/', $style)
            || preg_match('/(^|;)(max-)?(height|width):0(px|pt|em|%)?(;|$|!)/', $style) && str_contains($style, 'overflow:hidden')
            || preg_match('/(^|;)(text-indent|left|top|margin-left):-\d{3,}/', $style)) {
            return true;
        }
        if (preg_match('/(^|;)font-size:(\d*\.?\d+)(px|pt|em|rem|%)?/', $style, $m)) {
            $size = (float) $m[2];
            $unit = $m[3] ?? 'px';
            if ($size == 0 || (in_array($unit, ['px', 'pt', ''], true) && $size <= 2) || (in_array($unit, ['em', 'rem'], true) && $size <= 0.15) || ($unit === '%' && $size <= 15)) {
                return true;
            }
        }
        // White text where nothing sets a background: invisible on the usual white mail background.
        if (preg_match('/(^|;)color:(#fff\b|#ffffff\b|white\b|rgb\(255,255,255\))/', $style) && !self::hasBackground($el)) {
            return true;
        }
        return false;
    }

    private static function hasBackground(DOMElement $el): bool
    {
        for ($n = $el; $n instanceof DOMElement; $n = $n->parentNode) {
            if ($n->hasAttribute('bgcolor') || $n->hasAttribute('background')
                || preg_match('/background(-color|-image)?:/i', $n->getAttribute('style'))) {
                return true;
            }
        }
        return false;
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
