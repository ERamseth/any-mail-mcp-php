<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SplObjectStorage;

/**
 * The CSS that decides whether text of an HTML e-mail can be seen: style attributes plus the rules of its
 * <style> blocks, in the order and priority a mail program applies them. Only properties that can hide text are kept.
 * Rules that cannot be worked out here (unusual selectors or conditions) are not applied but remembered, see unresolved().
 */
final class Styles
{
    /** Assumed window width for @media rules: a computer, not a phone. */
    private const WIDTH = 1024;
    /** Limit for selectors × elements, so that a huge e-mail cannot keep the server busy. */
    private const MAX_WORK = 4_000_000;
    private const PROPERTIES = ['display', 'visibility', 'font-size', 'color', 'opacity', 'overflow', 'height', 'max-height', 'width', 'max-width',
        'text-indent', 'left', 'top', 'margin-left', 'clip', 'clip-path', 'transform', 'mso-hide', 'background-color', 'background-image'];

    /** @var SplObjectStorage<DOMElement, list<array{0: int, 1: array}>> matching rules per element, lowest priority first */
    private SplObjectStorage $rules;
    /** @var SplObjectStorage<DOMElement, true> elements a hiding rule may apply to, which could not be worked out */
    private SplObjectStorage $maybe;
    private bool $unknown = false;
    /** Whether a rule that sets colors could not be worked out */
    private bool $colorsUnknown = false;
    private int $order = 0;
    private int $work = 0;
    private readonly DOMXPath $xp;
    private readonly int $elements;
    /** @var array<string, true> tag names, ".class" and "#id" that occur in the e-mail: most rules are for others and need no search */
    private array $names = [];

    public function __construct(DOMDocument $doc)
    {
        $this->rules = new SplObjectStorage();
        $this->maybe = new SplObjectStorage();
        $this->xp = new DOMXPath($doc);
        $this->elements = $doc->getElementsByTagName('*')->length;
        $styles = iterator_to_array($doc->getElementsByTagName('style'));
        if ($styles === []) {
            return;
        }
        foreach ($doc->getElementsByTagName('*') as $el) {
            $this->names[$el->nodeName] = true;
            $this->names['#' . $el->getAttribute('id')] = true;
            foreach (preg_split('/\s+/', $el->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                $this->names['.' . $class] = true;
            }
        }
        foreach ($styles as $style) {
            $media = trim($style->getAttribute('media'));
            $css = preg_replace(['~/\*.*?(\*/|$)~s', '~<!--|-->~'], ['', ' '], $style->textContent) ?? '';
            $this->sheet($css, $media === '' ? true : self::media($media));
        }
    }

    /** @return array<string, string> the properties that apply to an element itself (nothing inherited), lower case */
    public function of(DOMElement $el): array
    {
        $rules = isset($this->rules[$el]) ? $this->rules[$el] : [];
        usort($rules, fn ($a, $b) => $a[0] <=> $b[0]); // stable: later rules stay behind earlier ones of the same priority
        $rules[] = [0, self::declarations($el->getAttribute('style'))];
        $out = [];
        foreach ([false, true] as $important) {
            foreach ($rules as [, $decls]) {
                foreach ($decls as $prop => [$value, $imp]) {
                    if ($imp === $important) {
                        $out[$prop] = $value;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * What could not be worked out: elements a hiding rule may apply to, and whether there are hiding rules
     * for which not even the elements are known.
     * @return array{0: list<DOMElement>, 1: bool}
     */
    public function unresolved(): array
    {
        return [iterator_to_array($this->maybe, false), $this->unknown];
    }

    /** Whether every rule that sets a text or background color could be worked out: then an element without one has none. */
    public function colorsKnown(): bool
    {
        return !$this->colorsUnknown;
    }

    // ------------------------------------------------------------ declarations

    /** @return array<string, array{0: string, 1: bool}> property => [value, important]; invalid values are skipped, as browsers do */
    public static function declarations(string $css): array
    {
        $out = [];
        foreach (explode(';', preg_replace('~/\*.*?(\*/|$)~s', '', $css) ?? '') as $d) {
            [$prop, $value] = array_pad(explode(':', $d, 2), 2, '');
            $prop = strtolower(trim(self::unescape($prop)));
            $value = strtolower(trim(preg_replace('/\s+/', ' ', self::unescape($value)) ?? ''));
            $important = preg_match('/\s*!\s*important$/', $value) === 1;
            $value = trim(preg_replace('/\s*!\s*important$/', '', $value) ?? '');
            if ($value === '') {
                continue;
            }
            foreach (self::longhands($prop, $value) as $p => $v) {
                if (in_array($p, self::PROPERTIES, true) && self::valid($p, $v) && ($important || !($out[$p][1] ?? false))) {
                    $out[$p] = [$v, $important];
                }
            }
        }
        return $out;
    }

    /** @return array<string, string> */
    private static function longhands(string $prop, string $value): array
    {
        if ($prop === 'font') {
            // [style weight …] size[/line-height] family: the size is the first number with a unit, or a zero
            return preg_match('~(?:^|\s)(\d*\.?\d+(?:px|pt|em|rem|%|vw|vh|ex|ch|pc|in|cm|mm)|0(?=[\s/]))~', $value, $m) ? ['font-size' => $m[1]]
                : (preg_match('/^(inherit|unset)$/', $value) ? ['font-size' => $value] : ['font-size' => 'medium']);
        }
        if ($prop === 'background') {
            $image = preg_match('/url\(|gradient\(/', $value) === 1;
            $color = preg_match('/#[0-9a-f]{3,8}\b|\b(?!url\(|[a-z-]*gradient\()[a-z]+\([^)]*\)/', $value, $m) ? $m[0]
                : (preg_match('/(?:^|\s)(?!none|repeat|no-repeat|center|top|left|right|bottom|scroll|fixed|cover|contain|initial|inherit|unset)([a-z]{3,})(?:\s|$)/', $value, $m)
                    ? $m[1] : 'transparent');
            return ['background-color' => $color, 'background-image' => $image ? 'url' : 'none'];
        }
        if ($prop === 'overflow-x' || $prop === 'overflow-y') {
            return ['overflow' => $value];
        }
        return [$prop => $value];
    }

    private static function valid(string $prop, string $value): bool
    {
        $global = preg_match('/^(inherit|initial|unset|revert)$/', $value) === 1;
        return $global || match ($prop) {
            'display' => preg_match('/^(none|block|inline|flex|grid|table|list-item|contents|flow|run-in|ruby|-webkit-|-moz-|-ms-)/', $value) === 1,
            'visibility' => in_array($value, ['visible', 'hidden', 'collapse'], true),
            'font-size' => self::px($value, 16.0) !== null,
            'opacity' => preg_match('/^[\d.]+%?$/', $value) === 1,
            default => true,
        };
    }

    /** A font size in pixels; null if the value is none. $parent: the size of the parent element. */
    public static function px(string $value, float $parent): ?float
    {
        static $names = ['xx-small' => 9.0, 'x-small' => 10.0, 'small' => 13.0, 'medium' => 16.0, 'large' => 18.0, 'x-large' => 24.0,
            'xx-large' => 32.0, 'xxx-large' => 48.0, 'initial' => 16.0];
        if (isset($names[$value])) {
            return $names[$value];
        }
        if (in_array($value, ['inherit', 'unset', 'revert'], true)) {
            return $parent;
        }
        if ($value === 'smaller' || $value === 'larger') {
            return $parent * ($value === 'smaller' ? 0.83 : 1.2);
        }
        if (str_starts_with($value, 'calc(') || str_starts_with($value, 'clamp(') || str_starts_with($value, 'max(') || str_starts_with($value, 'min(')) {
            return 16.0;
        }
        if (!preg_match('/^\+?(\d*\.?\d+)(px|pt|em|rem|%|vw|vh|ex|ch|pc|in|cm|mm|)$/', $value, $m)) {
            return null;
        }
        $n = (float) $m[1];
        return match ($m[2]) {
            'pt' => $n * 4 / 3, 'em' => $n * $parent, 'rem' => $n * 16, '%' => $n * $parent / 100, 'ex', 'ch' => $n * $parent / 2,
            'vw', 'vh' => $n * self::WIDTH / 100, 'pc' => $n * 16, 'in' => $n * 96, 'cm' => $n * 37.8, 'mm' => $n * 3.78,
            default => $n, // px; a number without unit works in the quirks mode most e-mails are shown in
        };
    }

    /** CSS color names as hex values. */
    private const COLORS = [
        'aliceblue' => 'f0f8ff', 'antiquewhite' => 'faebd7', 'aqua' => '00ffff', 'aquamarine' => '7fffd4', 'azure' => 'f0ffff', 'beige' => 'f5f5dc',
        'bisque' => 'ffe4c4', 'black' => '000000', 'blanchedalmond' => 'ffebcd', 'blue' => '0000ff', 'blueviolet' => '8a2be2', 'brown' => 'a52a2a',
        'burlywood' => 'deb887', 'cadetblue' => '5f9ea0', 'chartreuse' => '7fff00', 'chocolate' => 'd2691e', 'coral' => 'ff7f50', 'cornflowerblue' => '6495ed',
        'cornsilk' => 'fff8dc', 'crimson' => 'dc143c', 'cyan' => '00ffff', 'darkblue' => '00008b', 'darkcyan' => '008b8b', 'darkgoldenrod' => 'b8860b',
        'darkgray' => 'a9a9a9', 'darkgreen' => '006400', 'darkgrey' => 'a9a9a9', 'darkkhaki' => 'bdb76b', 'darkmagenta' => '8b008b', 'darkolivegreen' => '556b2f',
        'darkorange' => 'ff8c00', 'darkorchid' => '9932cc', 'darkred' => '8b0000', 'darksalmon' => 'e9967a', 'darkseagreen' => '8fbc8f', 'darkslateblue' => '483d8b',
        'darkslategray' => '2f4f4f', 'darkslategrey' => '2f4f4f', 'darkturquoise' => '00ced1', 'darkviolet' => '9400d3', 'deeppink' => 'ff1493',
        'deepskyblue' => '00bfff', 'dimgray' => '696969', 'dimgrey' => '696969', 'dodgerblue' => '1e90ff', 'firebrick' => 'b22222', 'floralwhite' => 'fffaf0',
        'forestgreen' => '228b22', 'fuchsia' => 'ff00ff', 'gainsboro' => 'dcdcdc', 'ghostwhite' => 'f8f8ff', 'gold' => 'ffd700', 'goldenrod' => 'daa520',
        'gray' => '808080', 'green' => '008000', 'greenyellow' => 'adff2f', 'grey' => '808080', 'honeydew' => 'f0fff0', 'hotpink' => 'ff69b4', 'indianred' => 'cd5c5c',
        'indigo' => '4b0082', 'ivory' => 'fffff0', 'khaki' => 'f0e68c', 'lavender' => 'e6e6fa', 'lavenderblush' => 'fff0f5', 'lawngreen' => '7cfc00',
        'lemonchiffon' => 'fffacd', 'lightblue' => 'add8e6', 'lightcoral' => 'f08080', 'lightcyan' => 'e0ffff', 'lightgoldenrodyellow' => 'fafad2',
        'lightgray' => 'd3d3d3', 'lightgreen' => '90ee90', 'lightgrey' => 'd3d3d3', 'lightpink' => 'ffb6c1', 'lightsalmon' => 'ffa07a', 'lightseagreen' => '20b2aa',
        'lightskyblue' => '87cefa', 'lightslategray' => '778899', 'lightslategrey' => '778899', 'lightsteelblue' => 'b0c4de', 'lightyellow' => 'ffffe0',
        'lime' => '00ff00', 'limegreen' => '32cd32', 'linen' => 'faf0e6', 'magenta' => 'ff00ff', 'maroon' => '800000', 'mediumaquamarine' => '66cdaa',
        'mediumblue' => '0000cd', 'mediumorchid' => 'ba55d3', 'mediumpurple' => '9370db', 'mediumseagreen' => '3cb371', 'mediumslateblue' => '7b68ee',
        'mediumspringgreen' => '00fa9a', 'mediumturquoise' => '48d1cc', 'mediumvioletred' => 'c71585', 'midnightblue' => '191970', 'mintcream' => 'f5fffa',
        'mistyrose' => 'ffe4e1', 'moccasin' => 'ffe4b5', 'navajowhite' => 'ffdead', 'navy' => '000080', 'oldlace' => 'fdf5e6', 'olive' => '808000',
        'olivedrab' => '6b8e23', 'orange' => 'ffa500', 'orangered' => 'ff4500', 'orchid' => 'da70d6', 'palegoldenrod' => 'eee8aa', 'palegreen' => '98fb98',
        'paleturquoise' => 'afeeee', 'palevioletred' => 'db7093', 'papayawhip' => 'ffefd5', 'peachpuff' => 'ffdab9', 'peru' => 'cd853f', 'pink' => 'ffc0cb',
        'plum' => 'dda0dd', 'powderblue' => 'b0e0e6', 'purple' => '800080', 'rebeccapurple' => '663399', 'red' => 'ff0000', 'rosybrown' => 'bc8f8f',
        'royalblue' => '4169e1', 'saddlebrown' => '8b4513', 'salmon' => 'fa8072', 'sandybrown' => 'f4a460', 'seagreen' => '2e8b57', 'seashell' => 'fff5ee',
        'sienna' => 'a0522d', 'silver' => 'c0c0c0', 'skyblue' => '87ceeb', 'slateblue' => '6a5acd', 'slategray' => '708090', 'slategrey' => '708090',
        'snow' => 'fffafa', 'springgreen' => '00ff7f', 'steelblue' => '4682b4', 'tan' => 'd2b48c', 'teal' => '008080', 'thistle' => 'd8bfd8', 'tomato' => 'ff6347',
        'turquoise' => '40e0d0', 'violet' => 'ee82ee', 'wheat' => 'f5deb3', 'white' => 'ffffff', 'whitesmoke' => 'f5f5f5', 'yellow' => 'ffff00',
        'yellowgreen' => '9acd32', 'initial' => '000000', 'revert' => '000000', 'canvastext' => '000000', 'canvas' => 'ffffff',
    ];

    /**
     * A color as red, green, blue (0–255) and opacity (0–1); null if this kind of value is not known here.
     * @return ?array{0: float, 1: float, 2: float, 3: float}
     */
    public static function rgba(string $value): ?array
    {
        if ($value === 'transparent') {
            return [0.0, 0.0, 0.0, 0.0];
        }
        $value = self::COLORS[$value] ?? $value;
        if (preg_match('/^#?([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/D', $value, $m)) {
            $hex = strlen($m[1]) <= 4 ? implode('', array_map(fn ($x) => $x . $x, str_split($m[1]))) : $m[1];
            $c = array_map(fn ($x) => (float) hexdec($x), str_split($hex, 2));
            return [$c[0], $c[1], $c[2], ($c[3] ?? 255.0) / 255];
        }
        if (!preg_match('/^(rgb|hsl)a?\(([^)]*)\)$/D', $value, $m)) {
            return null;
        }
        $p = preg_split('~[\s,/]+~', trim($m[2])) ?: [];
        if (count($p) < 3 || array_filter($p, fn ($x) => !preg_match('/^[-+]?\d*\.?\d+(%|deg)?$/D', $x)) !== []) {
            return null;
        }
        $alpha = isset($p[3]) ? (float) $p[3] / (str_ends_with($p[3], '%') ? 100 : 1) : 1.0;
        if ($m[1] === 'rgb') {
            return [...array_map(fn ($x) => max(0.0, min(255.0, str_ends_with($x, '%') ? (float) $x * 2.55 : (float) $x)), array_slice($p, 0, 3)), $alpha];
        }
        $h = fmod(fmod((float) $p[0], 360) + 360, 360) / 30;
        $s = max(0.0, min(1.0, (float) $p[1] / 100));
        $l = max(0.0, min(1.0, (float) $p[2] / 100));
        $part = fn (int $n) => 255 * ($l - $s * min($l, 1 - $l) * max(-1, min(fmod($n + $h, 12) - 3, 9 - fmod($n + $h, 12), 1)));
        return [$part(0), $part(8), $part(4), $alpha];
    }

    /** A length in pixels (1em = 16 px); a percentage as its number; null if the value is none or cannot be worked out. */
    public static function length(string $value): ?float
    {
        $value = preg_match('/^calc\(\s*([^()\s]+)\s*\)$/D', $value, $m) ? $m[1] : $value;
        if (!preg_match('/^([-+]?\d*\.?\d+)(px|pt|em|rem|%|vw|vh|ex|ch|pc|in|cm|mm|)$/D', $value, $m)) {
            return null;
        }
        return $m[2] === '%' ? (float) $m[1] : ($m[1][0] === '-' ? -1 : 1) * (float) self::px(ltrim($m[1], '+-') . $m[2], 16.0);
    }

    private static function unescape(string $s): string
    {
        return !str_contains($s, '\\') ? $s : (preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})\s?|(.))/su',
            fn ($m) => ($m[2] ?? '') !== '' ? $m[2] : (mb_chr((int) hexdec($m[1]), 'UTF-8') ?: ''), $s) ?? $s);
    }

    // ------------------------------------------------------------ style sheets

    /** @param ?bool $applies whether the conditions around these rules hold; null = unknown */
    private function sheet(string $css, ?bool $applies, int $depth = 0): void
    {
        $pos = 0;
        while ($applies !== false && $depth < 8 && preg_match('/\S/', $css, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $pos = $m[0][1];
            [$open, $char] = self::next($css, $pos, '{;}');
            $prelude = trim(substr($css, $pos, $open - $pos));
            if ($char !== '{') { // @import …; or a stray bracket
                $pos = $open + 1;
                continue;
            }
            $end = self::closing($css, $open);
            $block = substr($css, $open + 1, $end - $open - 1);
            $pos = $end + 1;
            if (!str_starts_with($prelude, '@')) {
                $this->rule($prelude, $block, $applies);
            } elseif (preg_match('/^@(media|supports|container|layer|scope|-moz-document|document)\b(.*)$/is', $prelude, $at)) {
                $holds = strtolower($at[1]) === 'media' ? self::media($at[2]) : null;
                $this->sheet($block, $holds === true ? $applies : $holds, $depth + 1);
            }
        }
    }

    /** @return array{0: int, 1: string} position of the next of these characters outside quotes, and which it is */
    private static function next(string $css, int $pos, string $chars): array
    {
        $re = '~"(?:\\\\.|[^"\\\\])*+"|\'(?:\\\\.|[^\'\\\\])*+\'|\\\\.|([' . preg_quote($chars, '~') . '])~s';
        while (preg_match($re, $css, $m, PREG_OFFSET_CAPTURE, $pos)) {
            if (isset($m[1])) {
                return [$m[1][1], $m[1][0]];
            }
            $pos = $m[0][1] + strlen($m[0][0]);
        }
        return [strlen($css), ''];
    }

    private static function closing(string $css, int $open): int
    {
        for ($depth = 1, $pos = $open + 1; ; $pos++) {
            [$pos, $char] = self::next($css, $pos, '{}');
            $depth += $char === '{' ? 1 : -1;
            if ($char === '' || $depth === 0) {
                return $pos;
            }
        }
    }

    /** Whether an @media condition holds for a mail program on a computer screen; null = unknown. */
    private static function media(string $query): ?bool
    {
        $result = false;
        foreach (explode(',', strtolower($query)) as $q) {
            $q = trim($q);
            $not = preg_match('/^not\s/', $q) === 1;
            $holds = true;
            foreach (preg_split('/\s+and\s+/', preg_replace('/^(not|only)\s+/', '', $q) ?? '') ?: [] as $part) {
                $one = self::feature(trim($part));
                $holds = $one === false || $holds === false ? false : ($one === null ? null : $holds);
            }
            $holds = $not && $holds !== null ? !$holds : $holds;
            if ($holds === true) {
                return true;
            }
            $result = $holds === null ? null : $result;
        }
        return $result;
    }

    private static function feature(string $f): ?bool
    {
        if (preg_match('/^[a-z]+$/', $f)) {
            return in_array($f, ['all', 'screen'], true);
        }
        if (preg_match('/^\(\s*(min|max)-(?:device-)?width\s*:\s*([\d.]+)(px|em|rem|)\s*\)$/', $f, $m)) {
            $w = (float) $m[2] * ($m[3] === 'px' || $m[3] === '' ? 1 : 16);
            return $m[1] === 'min' ? self::WIDTH >= $w : self::WIDTH <= $w;
        }
        if (preg_match('/^\(\s*-webkit-min-device-pixel-ratio\s*:\s*([\d.]+)\s*\)$/', $f, $m)) {
            return (float) $m[1] <= 1 ? true : null;
        }
        return match (preg_replace('/\s+/', '', $f)) {
            '(prefers-color-scheme:light)', '(orientation:landscape)' => true,
            '(prefers-color-scheme:dark)', '(orientation:portrait)' => false,
            default => null,
        };
    }

    private function rule(string $selectors, string $block, ?bool $applies): void
    {
        $decls = self::declarations($block);
        if ($decls === []) {
            return;
        }
        $hides = self::canHide($decls);
        $colors = isset($decls['color']) || isset($decls['background-color']) || isset($decls['background-image']);
        if ($applies === null && !$hides) {
            $this->colorsUnknown = $this->colorsUnknown || $colors;
            return;
        }
        $this->order++;
        for ($pos = 0, $n = strlen($selectors); $pos < $n; $pos = $end + 1) {
            $end = self::comma($selectors, $pos);
            [$xpath, $priority, $exact] = $this->selector(trim(substr($selectors, $pos, $end - $pos)));
            if ($xpath === '') {
                continue; // matches no text here, e.g. ::before, :hover or a class that does not occur
            }
            $this->work += $this->elements;
            $nodes = $xpath === null || $this->work > self::MAX_WORK ? false : @$this->xp->query($xpath);
            if ($nodes === false) {
                $this->unknown = $this->unknown || $hides;
                $this->colorsUnknown = $this->colorsUnknown || $colors;
                continue;
            }
            foreach ($nodes as $el) {
                if ($exact && $applies === true) {
                    $this->rules[$el] = [...(isset($this->rules[$el]) ? $this->rules[$el] : []), [$priority, $decls]];
                    continue;
                }
                $this->colorsUnknown = $this->colorsUnknown || ($colors && $applies !== false);
                if ($hides) {
                    $this->maybe[$el] = true;
                }
            }
        }
    }

    /** Whether these declarations are of the kind that hides text (white text aside: too common to warn about). */
    private static function canHide(array $decls): bool
    {
        $css = array_map(fn ($d) => $d[0], $decls);
        return Visible::hidesAll($css) || ($css['visibility'] ?? '') === 'hidden'
            || (isset($css['font-size']) && self::px($css['font-size'], 16.0) <= Visible::TINY)
            || (isset($css['color']) && (self::rgba($css['color'])[3] ?? 1.0) <= Visible::FAINT);
    }

    // ------------------------------------------------------------ selectors

    /** Position of the next comma outside brackets and quotes. */
    private static function comma(string $s, int $pos): int
    {
        for ($depth = 0; ; $pos++) {
            [$pos, $char] = self::next($s, $pos, ',()[]');
            if ($char === '' || ($char === ',' && $depth <= 0)) {
                return $pos;
            }
            $depth += match ($char) { '(', '[' => 1, ')', ']' => -1, default => 0 };
        }
    }

    /**
     * A CSS selector as XPath. Null: not understood; '': matches no text in this e-mail.
     * Not exact: a condition was left out, so it finds too many elements rather than too few.
     * @return array{0: ?string, 1: int, 2: bool} expression, priority, exact
     */
    private function selector(string $s): array
    {
        $xpath = '//*';
        $priority = 0;
        $exact = true;
        $pos = 0;
        $n = strlen($s);
        while ($pos < $n) {
            $c = $this->compound($s, $pos);
            if ($c === null || $c[0] === '') {
                return [$c === null ? null : '', 0, true];
            }
            $xpath .= $c[0];
            $priority += $c[1];
            $exact = $exact && $c[2];
            if ($pos >= $n) {
                return [$xpath, $priority, $exact];
            }
            if (!preg_match('/\G\s*([>+~]?)\s*/', $s, $m, 0, $pos) || $m[0] === '') {
                return [null, 0, true];
            }
            $pos += strlen($m[0]);
            $xpath .= match ($m[1]) {
                '>' => '/*', '+' => '/following-sibling::*[1]', '~' => '/following-sibling::*', default => '//*',
            };
        }
        return [null, 0, true]; // empty, or ends with a combinator
    }

    /** One part of a selector without spaces, e.g. td.x[width="1"]; moves $pos behind it. @return ?array{0: string, 1: int, 2: bool} */
    private function compound(string $s, int &$pos, bool $negated = false): ?array
    {
        $ident = '(?:[-\w\x80-\xff]|\\\\[0-9a-fA-F]{1,6}\s?|\\\\.)+';
        $xpath = '';
        $priority = 0;
        $exact = true;
        $start = $pos;
        while (preg_match('~\G(?:(\*)|([.#]?)(' . $ident . ')|\[\s*(' . $ident . ')\s*(?:([\~|^$*]?=)\s*("[^"]*"|\'[^\']*\'|[^\]\s]+)\s*([is]?)\s*)?\]'
            . '|(::?)([-\w]+)(\((?:[^()]|\([^()]*\))*\))?)~s', $s, $m, PREG_UNMATCHED_AS_NULL, $pos)) {
            if ($m[2] === '' && $pos > $start) {
                return null; // a tag name can only come first
            }
            $pos += strlen($m[0]);
            if ($m[1] !== null) {
                $xpath .= '[true()]';
                continue;
            }
            if ($m[3] !== null) {
                $name = self::unescape($m[3]);
                if (!$negated && !isset($this->names[$m[2] . ($m[2] === '' ? strtolower($name) : $name)])) {
                    $pos = strlen($s);
                    return ['', 0, true];
                }
                $name = self::literal($name);
                if ($name === null) {
                    return null;
                }
                [$test, $weight] = match ($m[2]) {
                    '#' => ['@id=' . $name, 1_000_000],
                    '.' => ['contains(concat(" ",normalize-space(@class)," "),concat(" ",' . $name . '," "))', 1000],
                    default => ['name()=' . strtolower($name), 1],
                };
            } elseif ($m[4] !== null) {
                $attr = strtolower(self::unescape($m[4]));
                $value = self::literal(self::unescape(trim((string) $m[6], '"\'')));
                if (!preg_match('/^[a-z_][-\w]*$/D', $attr) || $value === null) {
                    return null;
                }
                $a = '@' . $attr;
                $exact = $exact && $m[7] !== 'i';
                $test = $m[7] === 'i' ? $a : match ($m[5]) {
                    null => $a,
                    '=' => $a . '=' . $value,
                    '^=' => 'starts-with(' . $a . ',' . $value . ')',
                    '*=' => 'contains(' . $a . ',' . $value . ')',
                    '~=' => 'contains(concat(" ",normalize-space(' . $a . ')," "),concat(" ",' . $value . '," "))',
                    '$=' => $a . ' and substring(' . $a . ',string-length(' . $a . ')-string-length(' . $value . ')+1)=' . $value,
                    '|=' => $a . '=' . $value . ' or starts-with(' . $a . ',concat(' . $value . ',"-"))',
                };
                $weight = 1000;
            } else {
                $name = strtolower((string) $m[9]);
                if ($m[8] === '::' || in_array($name, ['before', 'after', 'first-line', 'first-letter', 'hover', 'focus', 'focus-within', 'focus-visible',
                    'active', 'visited', 'target', 'checked'], true)) {
                    $pos = strlen($s);
                    return ['', 0, true]; // generated text, or a state the e-mail is not in when it is read
                }
                $inner = null;
                if ($name === 'not' && $m[10] !== null) {
                    $arg = trim(substr($m[10], 1, -1));
                    $at = 0;
                    $inner = $this->compound($arg, $at, true);
                    $inner = $inner !== null && $inner[0] !== '' && $inner[2] && $at === strlen($arg) ? $inner : null;
                }
                [$test, $weight] = match (true) {
                    $inner !== null => ['not(self::*' . $inner[0] . ')', $inner[1]],
                    $name === 'link' => ['@href', 1000],
                    $name === 'root' => ['name()="html"', 1000],
                    $name === 'first-child' => ['not(preceding-sibling::*)', 1000],
                    $name === 'last-child' => ['not(following-sibling::*)', 1000],
                    $name === 'only-child' => ['not(preceding-sibling::*) and not(following-sibling::*)', 1000],
                    default => [null, 0],
                };
                if ($test === null) {
                    $exact = false;
                    $test = 'true()';
                }
            }
            $xpath .= '[' . $test . ']';
            $priority += $weight;
        }
        return $pos === $start ? null : [$xpath, $priority, $exact];
    }

    /** A string as XPath literal; null if XPath cannot express it. */
    private static function literal(string $s): ?string
    {
        return !str_contains($s, '"') ? '"' . $s . '"' : (!str_contains($s, "'") ? "'" . $s . "'" : null);
    }
}
