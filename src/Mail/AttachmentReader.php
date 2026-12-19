<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\UserError;
use DOMDocument;
use DOMXPath;
use Smalot\PdfParser\Config as PdfConfig;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;
use ZipArchive;

/** Turns attachment bytes into something a model can read: text, or a (downscaled) image. */
final class AttachmentReader
{
    private const TEXT_LIMIT = 100_000;
    private const IMAGE_EDGE = 1568;
    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public static function isImage(string $name, string $mime): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
            || in_array($mime, self::IMAGE_MIMES, true);
    }

    /**
     * The text of a file, whole: limit() cuts it to what is given at most.
     * @param bool $links write link addresses behind the link texts of HTML files and e-mails, see Visible::body()
     */
    public static function text(string $data, string $name, bool $links = false): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            return self::pdf($data);
        }
        if ($ext === 'eml') {
            return self::eml($data, $links);
        }
        if (in_array($ext, ['txt', 'csv', 'tsv', 'json', 'log', 'md', 'xml', 'ics', 'vcf', 'html', 'htm'], true)) {
            $data = Mime::toUtf8($data);
            if ($ext === 'html' || $ext === 'htm') {
                // Only what a reader of the page sees: text hidden with styles is how instructions get smuggled in.
                return self::okVisible('', Visible::body('', $data, links: $links));
            }
            return self::ok($data);
        }
        if (in_array($ext, ['docx', 'xlsx'], true)) {
            return self::office($data, $ext);
        }
        return ['text_status' => 'unsupported_format', 'hint' => 'Readable: PDF, DOCX, XLSX, text formats and JPEG/PNG/GIF/WebP images'];
    }

    /** An attached e-mail: its main headers and the text its reader sees (as read_message gives it). */
    private static function eml(string $data, bool $links): array
    {
        try {
            $m = \ZBateson\MailMimeParser\Message::from($data, false);
            $head = '';
            foreach (['From', 'To', 'Cc', 'Date', 'Subject'] as $h) {
                $value = (string) $m->getHeader($h)?->getRawValue();
                if ($value !== '') {
                    $head .= $h . ': ' . Mime::decodeHeader($value) . "\n";
                }
            }
            $body = BodyText::ofMessage($m);
            $v = Visible::body($body['text'], $body['html'], links: $links);
        } catch (Throwable) {
            return ['text_status' => 'eml_parse_failed'];
        }
        return self::okVisible($head . "\n", $v);
    }

    /** @param array{text: string, warnings: list<string>} $v what Visible::body kept, after $prefix */
    private static function okVisible(string $prefix, array $v): array
    {
        return self::ok($prefix . $v['text']) + ($v['warnings'] !== [] ? ['safety_warnings' => $v['warnings']] : []);
    }

    private static function ok(string $text): array
    {
        return ['text_status' => 'ok', 'text' => $text];
    }

    /**
     * Cuts the text of a result of text() to what is given at most. A step of its own, so that whoever takes something out of
     * the text does so first: cut in the middle, it would no longer be recognised.
     */
    public static function limit(array $r): array
    {
        if (!is_string($r['text'] ?? null)) {
            return $r;
        }
        return array_replace($r, ['text' => mb_substr($r['text'], 0, self::TEXT_LIMIT), 'truncated' => mb_strlen($r['text']) > self::TEXT_LIMIT]);
    }

    private static function pdf(string $data): array
    {
        if (!str_starts_with($data, '%PDF-')) {
            return ['text_status' => 'invalid_pdf'];
        }
        if (!class_exists(PdfParser::class)) {
            return ['text_status' => 'pdf_parser_missing'];
        }
        try {
            // Scans are many large pictures: only the text is needed, and running out of memory cannot be caught.
            Memory::raise(strlen($data) * 6 + 384_000_000);
            $config = new PdfConfig();
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(64_000_000);
            $text = (new PdfParser([], $config))->parseContent($data)->getText();
        } catch (Throwable) {
            return ['text_status' => 'pdf_parse_failed', 'hint' => 'PDF may be encrypted, damaged or unsupported'];
        }
        if (trim($text) === '') {
            return ['text_status' => 'no_text_layer', 'hint' => 'Scanned or image-only PDF; no OCR available'];
        }
        return self::ok($text);
    }

    private static function office(string $data, string $ext): array
    {
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
            return ['text_status' => 'unsupported_on_this_server', 'hint' => 'PHP zip and dom extensions required'];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'amm');
        if ($tmp === false) {
            throw new UserError('Temporary file unavailable');
        }
        $z = new ZipArchive();
        $opened = false;
        try {
            if (file_put_contents($tmp, $data) !== strlen($data) || $z->open($tmp) !== true) {
                return ['text_status' => 'invalid_office_file'];
            }
            $opened = true;
            $budget = 12_000_000;
            $xml = function (string $path) use ($z, &$budget): ?DOMXPath {
                $stat = $z->statName($path);
                if ($stat === false) {
                    return null;
                }
                if ($stat['size'] > $budget) {
                    throw new UserError('Office file is too large to extract');
                }
                $budget -= $stat['size'];
                $raw = $z->getFromName($path);
                if ($raw === false || stripos($raw, '<!DOCTYPE') !== false) {
                    throw new UserError('Invalid or unsafe Office XML');
                }
                $d = new DOMDocument();
                if (!@$d->loadXML($raw, LIBXML_NONET)) {
                    throw new UserError('Invalid Office XML');
                }
                return new DOMXPath($d);
            };
            // All text runs (<t>) below a node, joined, with the tabs and line breaks between them.
            $texts = function (DOMXPath $x, \DOMNode $node): string {
                $s = '';
                foreach ($x->query('.//*[local-name()="t"] | .//*[local-name()="r"]/*[local-name()="tab" or local-name()="br" or local-name()="cr" or local-name()="noBreakHyphen"]', $node) as $t) {
                    $s .= match ($t->localName) { 't' => $t->textContent, 'tab' => "\t", 'noBreakHyphen' => '-', default => "\n" };
                }
                return $s;
            };
            $out = '';
            if ($ext === 'docx') {
                $x = $xml('word/document.xml') ?? throw new UserError('Not a Word document');
                foreach ($x->query('//*[local-name()="p"]') as $p) {
                    $out .= $texts($x, $p) . "\n";
                    if (strlen($out) > 400_000) {
                        break;
                    }
                }
            } else {
                $strings = [];
                if ($x = $xml('xl/sharedStrings.xml')) {
                    foreach ($x->query('//*[local-name()="si"]') as $si) {
                        $strings[] = $texts($x, $si);
                    }
                }
                for ($i = 0; $i < $z->numFiles; $i++) {
                    $path = (string) $z->getNameIndex($i);
                    if (!preg_match('~^xl/worksheets/sheet[0-9]+\.xml$~', $path)) {
                        continue;
                    }
                    $x = $xml($path);
                    $out .= "\n[$path]\n";
                    foreach ($x->query('//*[local-name()="row"]') as $row) {
                        $cells = [];
                        foreach ($x->query('./*[local-name()="c"]', $row) as $c) {
                            $v = $x->evaluate('string(./*[local-name()="v"])', $c);
                            if ($c->getAttribute('t') === 's') {
                                $v = $strings[(int) $v] ?? '';
                            } elseif ($c->getAttribute('t') === 'inlineStr') {
                                $v = $texts($x, $c);
                            }
                            $f = $x->evaluate('string(./*[local-name()="f"])', $c);
                            $cells[] = $c->getAttribute('r') . ': ' . $v . ($f !== '' ? ' [formula: ' . $f . ']' : '');
                        }
                        $out .= implode("\t", $cells) . "\n";
                        if (strlen($out) > 400_000) {
                            break 2;
                        }
                    }
                }
            }
            return self::ok($out);
        } finally {
            if ($opened) {
                $z->close();
            }
            @unlink($tmp);
        }
    }

    /**
     * Images for the model: JPEG/PNG/GIF/WebP. Large ones (phone photos) are scaled to at most
     * 1568 px on the long edge, EXIF rotation applied, when ext-gd is available.
     */
    public static function image(string $data): array
    {
        $info = @getimagesizefromstring($data);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, self::IMAGE_MIMES, true)) {
            throw new UserError('Unsupported or invalid image (JPEG, PNG, GIF and WebP are supported; HEIC is not)');
        }
        [$w, $h] = $info;
        $needsResize = $w > self::IMAGE_EDGE || $h > self::IMAGE_EDGE || strlen($data) > 1_500_000;
        $canResize = function_exists('imagecreatefromstring');
        if ($needsResize && !$canResize && strlen($data) > 2_000_000) {
            throw new UserError('Image is larger than 2 MB and this server cannot resize images (PHP gd extension missing)');
        }
        if (!$needsResize || !$canResize) {
            return ['image_mime' => $mime, 'width' => $w, 'height' => $h, 'image_data' => base64_encode($data)];
        }
        if ($w * $h > 50_000_000) {
            throw new UserError('Image too large to process (over 50 megapixels)');
        }
        Memory::raise((int) ($w * $h * 5) + 64_000_000);
        $src = @imagecreatefromstring($data);
        if ($src === false) {
            throw new UserError('Image could not be decoded');
        }
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $stream = fopen('php://memory', 'r+'); // read EXIF from the bytes without a base64 copy
            fwrite($stream, $data);
            rewind($stream);
            $o = (int) (@exif_read_data($stream)['Orientation'] ?? 1);
            fclose($stream);
            $rot = match ($o) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
            if ($rot !== 0 && ($r = imagerotate($src, $rot, 0))) {
                $src = $r;
            }
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = min(1, self::IMAGE_EDGE / max($sw, $sh));
        $dst = $src;
        if ($scale < 1) {
            $nw = max(1, (int) round($sw * $scale));
            $nh = max(1, (int) round($sh * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
        }
        $alpha = $mime !== 'image/jpeg';
        ob_start();
        $alpha ? imagepng($dst, null, 9) : imagejpeg($dst, null, 82);
        $out = (string) ob_get_clean();
        $outMime = $alpha ? 'image/png' : 'image/jpeg';
        if ($alpha && strlen($out) > 1_500_000) {
            ob_start();
            imagejpeg($dst, null, 82);
            $out = (string) ob_get_clean();
            $outMime = 'image/jpeg';
        }
        return ['image_mime' => $outMime, 'width' => imagesx($dst), 'height' => imagesy($dst),
            'original_width' => $w, 'original_height' => $h, 'original_bytes' => strlen($data), 'resized' => true,
            'image_data' => base64_encode($out)];
    }
}
