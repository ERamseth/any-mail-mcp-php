<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

/**
 * What an HTML e-mail carries without showing it to its reader: comments, attributes, link addresses, and everything
 * else between < and >. A person who approves an e-mail must see this too, or data could leave unnoticed
 * behind a harmless text. (Text hidden with styles is found by Visible.)
 */
final class Unseen
{
    private const TAGS = ['a', 'abbr', 'address', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'body', 'br', 'caption', 'center', 'cite', 'code',
        'col', 'colgroup', 'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'head', 'header', 'hr', 'html', 'i', 'img', 'ins', 'kbd', 'li', 'link', 'main', 'mark', 'meta', 'nav', 'nobr', 'ol', 'p', 'pre', 'q', 's', 'samp',
        'section', 'small', 'span', 'strike', 'strong', 'style', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'title', 'tr', 'tt',
        'u', 'ul', 'var', 'wbr'];
    /** Attributes for layout: with a short value they are listed apart as formatting, so that the rest stays readable. */
    private const LAYOUT = ['align', 'alt', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'charset', 'class', 'color', 'colspan', 'content', 'dir', 'face', 'height',
        'hidden', 'http-equiv', 'id', 'lang', 'link', 'name', 'nowrap', 'rel', 'role', 'rowspan', 'size', 'span', 'start', 'style', 'target', 'text', 'type', 'valign', 'vlink', 'width',
        'xmlns'];
    private const ADDRESSES = ['href', 'src', 'background', 'action', 'cite', 'poster', 'data', 'longdesc', 'srcset', 'formaction', 'xlink:href'];
    /** Markup that says nothing: the usual document types and the XML line. */
    private const USUAL = '~^(!doctype html( public "-//w3c//dtd x?html [\d.]+( transitional| strict| frameset)?//en"( "http://www\.w3\.org/tr/[a-z0-9/.-]+")?)?'
        . '|!\[endif\]|\?xml( version="1\.[01]"| encoding="[a-z0-9-]{1,20}"){0,2} ?\?)$~i';
    /** Longest value of a layout attribute that still counts as formatting. */
    private const SHORT = 80;
    private const SHORT_STYLE = 400;

    /** Comments, other markup, tags with their attributes; a tag whose quotes never close runs to the end, as mail programs read it. */
    private const TOKEN = '~<!--(?:-?>|(.*?)(?:--!?>|$))|<([!?][^>]*+)(?:>|$)'
        . '|<(/?)([a-zA-Z][^\s/>]*+)((?:"[^"]*+"|\'[^\']*+\'|[^>"\'])*+)(?:>|$)|<([a-zA-Z].*+)|<(/[^>]*+)(?:>|$)~s';

    /**
     * Everything between < and > is listed here, whatever it is. Everything else is text: it must be in $shown (the preview
     * and what was reported as hidden), or it is listed as well. So no part of the HTML depends on how a parser reads it.
     * @param string $shown the text shown for approval, and the hidden texts that are listed already
     * @return array{links: list<string>, hidden: list<string>, formatting: list<string>, complete: bool} link and picture addresses;
     *         other content that is not shown, each with what it is; the layout attributes (each once); false if the HTML could not be read
     */
    public static function inHtml(string $html, string $shown): array
    {
        $links = [];
        $hidden = [];
        $layout = [];
        $unknown = [];
        $found = preg_match_all(self::TOKEN, $html, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($tokens ?: [] as $t) {
            if ($t[4] === null) {
                $what = $t[2] !== null ? 'Markup' : ($t[6] !== null || $t[7] !== null ? 'Tag' : 'Comment');
                $text = trim((string) ($t[1] ?? $t[2] ?? $t[6] ?? $t[7]));
                if ($text !== '' && !preg_match(self::USUAL, $text)) {
                    $hidden[] = $what . ': ' . $text;
                }
                continue;
            }
            $tag = strtolower($t[4]);
            $rest = (string) $t[5];
            if (!in_array($tag, self::TAGS, true) && ($t[3] !== '/' || !isset($unknown[$tag]))) {
                $hidden[] = 'Tag: ' . $t[4];
                $unknown[$tag] = true;
            }
            if ($t[3] === '/') {
                if (trim($rest) !== '') {
                    $hidden[] = 'In </' . $tag . '>: ' . trim($rest);
                }
                continue;
            }
            $attribute = '~([^\s=/>"\']+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+))?~';
            preg_match_all($attribute, $rest, $attrs, PREG_SET_ORDER);
            $left = trim((string) preg_replace($attribute, '', $rest), " \t\r\n/");
            if ($left !== '') {
                $hidden[] = 'In <' . $tag . '>: ' . $left;
            }
            foreach ($attrs as $a) {
                $name = strtolower($a[1]);
                $value = trim(html_entity_decode(trim($a[2] ?? '', '"\''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (in_array($name, self::ADDRESSES, true)) {
                    self::link($links, $value);
                } elseif ($name === 'style' && preg_match_all('~url\(\s*["\']?([^"\')]+)~i', $value, $urls)) {
                    array_map(function (string $u) use (&$links): void {
                        self::link($links, trim($u));
                    }, $urls[1]);
                    $hidden[] = 'style: ' . $value;
                } elseif (in_array($name, self::LAYOUT, true) && strlen($value) <= ($name === 'style' ? self::SHORT_STYLE : self::SHORT) && !str_contains($value, '/*')) {
                    $layout[$name . ($value !== '' ? ': ' . $value : '')] = true;
                } else {
                    $hidden[] = $name . ($value !== '' ? ': ' . $value : '');
                }
            }
        }
        $bare = fn (string $s) => preg_replace('/[^\p{L}\p{N}]+/u', '', $s); // spacing and how characters are written do not count
        $shown = $bare($shown);
        $at = 0;
        foreach (preg_split(self::TOKEN, $html) ?: [] as $text) {
            $part = $bare(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($part === null || $shown === null) {
                $found = false; // not valid UTF-8
                break;
            }
            $pos = $part === '' ? $at : (strpos($shown, $part, $at) ?: strpos($shown, $part));
            if ($pos === false) {
                $hidden[] = 'Text that is not in the preview: ' . trim($text);
            } else {
                $at = $pos + strlen($part);
            }
        }
        return ['links' => array_keys($links), 'hidden' => $hidden, 'formatting' => array_map('strval', array_keys($layout)),
            'complete' => $found !== false && preg_last_error() === PREG_NO_ERROR];
    }

    private static function link(array &$links, string $address): void
    {
        if ($address !== '' && $address !== '#' && !preg_match('/^cid:[^\s]{1,120}$/Di', $address)) {
            $links[$address] = true;
        }
    }

    /**
     * Whether the plain-text version says something else than the visible text (mail programs show one or the other).
     * Spacing, line breaks and invisible characters do not count here, nor do link addresses written out behind a label,
     * nor the mailbox's own signature, which may read differently in the two versions.
     * @param list<string> $links see inHtml()
     * @param list<array{0: string, 1: string}> $signatures each as it reads in the plain-text version and in the visible text
     */
    public static function textDiffers(string $text, string $visible, array $links, array $signatures = []): bool
    {
        $bare = function (string $s) use ($links): string {
            foreach ($links as $link) {
                $short = rtrim((string) preg_replace('~^(https?://(www\.)?|mailto:|tel:)~i', '', $link), '/');
                $s = str_replace(['(' . $link . ')', '(' . $short . ')'], '', $s);
            }
            return preg_replace('/[\s\x{00A0}]+/u', '', Visible::cleanText($s)[0]) ?? $s;
        };
        $text = $bare($text);
        $visible = $bare($visible);
        foreach ($signatures as [$inText, $inVisible]) {
            $a = strrpos($text, $inText = $bare($inText));
            $b = strrpos($visible, $inVisible = $bare($inVisible));
            if ($inText !== '' && $inVisible !== '' && $a !== false && $b !== false) {
                $text = substr_replace($text, '', $a, strlen($inText));
                $visible = substr_replace($visible, '', $b, strlen($inVisible));
                break;
            }
        }
        return str_replace('--', '', $text) !== str_replace('--', '', $visible); // the line above a signature
    }

    /**
     * HTML without what no reader sees and no e-mail needs: comments, scripts and the like. Applied to e-mails written here,
     * so that the list of unseen content stays short; it does not replace that list.
     */
    public static function strip(string $html): string
    {
        return preg_replace(['~<!--(?:-?>|.*?(?:--!?>|$))~s', '~<(script|template|title)\b.*?(</\1\s*>|$)~is', '~<!(?!doctype\b)[^>]*>~i'], '', $html) ?? $html;
    }
}
