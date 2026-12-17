<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\UserError;
use DOMDocument;
use DOMXPath;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;
use ZipArchive;

/** Turns attachment bytes into something a model can read: text, or a (downscaled) image. */
final class AttachmentReader
{
    private const TEXT_LIMIT = 100_000;
    private const IMAGE_EDGE = 1568;

    public static function isImage(string $name, string $mime): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
            || in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    public static function text(string $data, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            return self::pdf($data);
        }
        if (in_array($ext, ['txt', 'csv', 'tsv', 'json', 'log', 'md', 'xml', 'ics', 'vcf', 'eml', 'html', 'htm'], true)) {
            if ($ext === 'eml') {
                return self::eml($data);
            }
            if (!mb_check_encoding($data, 'UTF-8')) {
                $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
            }
            if ($ext === 'html' || $ext === 'htm') {
                // Only what a reader of the page sees: text hidden with styles is how instructions get smuggled in.
                $v = Visible::body('', $data);
                return self::ok($v['text']) + ($v['warnings'] !== [] ? ['safety_warnings' => $v['warnings']] : []);
            }
            return self::ok($data);
        }
        if (in_array($ext, ['docx', 'xlsx'], true)) {
            return self::office($data, $ext);
        }
        return ['text_status' => 'unsupported_format', 'hint' => 'Readable: PDF, DOCX, XLSX, text formats and JPEG/PNG/GIF/WebP images'];
    }

    /** An attached e-mail: its main headers and the text its reader sees (as read_message gives it). */
    private static function eml(string $data): array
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
            $v = Visible::body((string) $m->getTextContent(), (string) $m->getHtmlContent());
        } catch (Throwable) {
            return ['text_status' => 'eml_parse_failed'];
        }
        return self::ok($head . "\n" . $v['text']) + ($v['warnings'] !== [] ? ['safety_warnings' => $v['warnings']] : []);
    }

    private static function ok(string $text): array
    {
        return ['text_status' => 'ok', 'text' => mb_substr($text, 0, self::TEXT_LIMIT), 'truncated' => mb_strlen($text) > self::TEXT_LIMIT];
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
            $text = (new PdfParser())->parseContent($data)->getText();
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
            $out = '';
            if ($ext === 'docx') {
                $x = $xml('word/document.xml') ?? throw new UserError('Not a Word document');
                foreach ($x->query('//*[local-name()="p"]') as $p) {
                    $line = '';
                    foreach ($x->query('.//*[local-name()="t"]', $p) as $t) {
                        $line .= $t->textContent;
                    }
                    $out .= $line . "\n";
                    if (strlen($out) > 400_000) {
                        break;
                    }
                }
            } else {
                $strings = [];
                if ($x = $xml('xl/sharedStrings.xml')) {
                    foreach ($x->query('//*[local-name()="si"]') as $si) {
                        $v = '';
                        foreach ($x->query('.//*[local-name()="t"]', $si) as $t) {
                            $v .= $t->textContent;
                        }
                        $strings[] = $v;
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
                                $v = '';
                                foreach ($x->query('.//*[local-name()="t"]', $c) as $t) {
                                    $v .= $t->textContent;
                                }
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
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            throw new UserError('Unsupported or invalid image (JPEG, PNG, GIF and WebP are supported; HEIC is not)');
        }
        [$w, $h] = $info;
        $needsResize = $w > self::IMAGE_EDGE || $h > self::IMAGE_EDGE || strlen($data) > 1_500_000;
        if (!$needsResize) {
            return ['image_mime' => $mime, 'width' => $w, 'height' => $h, 'image_data' => base64_encode($data)];
        }
        if (!function_exists('imagecreatefromstring')) {
            if (strlen($data) > 2_000_000) {
                throw new UserError('Image is larger than 2 MB and this server cannot resize images (PHP gd extension missing)');
            }
            return ['image_mime' => $mime, 'width' => $w, 'height' => $h, 'image_data' => base64_encode($data)];
        }
        if ($w * $h > 50_000_000) {
            throw new UserError('Image too large to process (over 50 megapixels)');
        }
        self::raiseMemory((int) ($w * $h * 5) + 64_000_000);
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

    private static function raiseMemory(int $need): void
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
