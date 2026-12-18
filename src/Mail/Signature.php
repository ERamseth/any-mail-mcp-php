<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

/**
 * Appends the account signature to a compose array.
 *
 * Account config: signature = [
 *   text, html,                       one signature, or
 *   variants => [[text, html], ...],  several, one picked at random per message (rotation)
 *   images => [key => file],          logo files in <data>/signature-assets/, referenced in html as "cid:key"
 *   images_mode => link|embed,        link (default): hosted URL, no attachment, no paperclip icon
 * ]                                   embed: inline multipart/related part (shows when images are blocked)
 *
 * Tip for crisp logos: store PNGs at 2x the display size and set width/height in the html.
 */
final class Signature
{
    public function __construct(private readonly string $assetDir, private readonly string $assetBaseUrl)
    {
    }

    public function apply(array $account, array $compose): array
    {
        $sig = $account['signature'];
        $variants = $sig['variants'] ?? [];
        if ($variants !== []) {
            $pick = $variants[random_int(0, count($variants) - 1)];
            $sig['text'] = $pick['text'] ?? null;
            $sig['html'] = $pick['html'] ?? null;
        }
        $text = $sig['text'];
        $html = $sig['html'];
        if ($text === null && $html === null) {
            return $compose;
        }
        $text ??= self::plainText((string) $html);
        if ($account['plain_text'] ?? false) {
            $html = null; // the mailbox sends text only: the signature's text version is all that is used
        }
        $body = rtrim((string) ($compose['body'] ?? ''));
        $compose['body'] = $body . "\n\n-- \n" . $text;
        $compose['html'] ??= null;
        if ($html === null) {
            if ($compose['html'] !== null) {
                $compose['html'] .= '<br><br>-- <br>' . Mime::textToHtml($text);
            }
            return $compose;
        }
        // An HTML signature turns a plain-text message into text + HTML, so the signature renders.
        $compose['html'] ??= '<div>' . Mime::textToHtml($body) . '</div>';

        if ($sig['images_mode'] !== 'embed') {
            $compose['html'] .= '<br><br>' . $this->linkImages($html, $sig['images']);
            return $compose;
        }
        foreach ($sig['images'] as $key => $file) {
            $path = $this->assetPath((string) $file);
            if ($path === null) {
                $html = str_replace('cid:' . $key, '', $html);
                continue;
            }
            $cid = $key . '.' . bin2hex(random_bytes(6)) . '@sig';
            $html = str_replace('cid:' . $key, 'cid:' . $cid, $html);
            $compose['inline'][] = ['cid' => $cid, 'name' => basename($path),
                'mime' => Mime::guessMime($path), 'data' => (string) file_get_contents($path)];
        }
        $compose['html'] .= '<br><br>' . $html;
        return $compose;
    }

    /** Points each "cid:key" image at its hosted URL; images whose file is missing are blanked out. */
    public function linkImages(string $html, array $images): string
    {
        foreach ($images as $key => $file) {
            $path = $this->assetPath((string) $file);
            $html = str_replace('cid:' . $key, $path !== null ? htmlspecialchars($this->assetUrl($path), ENT_QUOTES, 'UTF-8') : '', $html);
        }
        return $html;
    }

    /** Plain-text version of an HTML signature; link addresses are written out unless the label already shows them. */
    public static function plainText(string $html): string
    {
        $html = preg_replace_callback('~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>~is', function (array $m): string {
            $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $label = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $bare = rtrim((string) preg_replace('~^(https?://(www\.)?|mailto:|tel:)~i', '', $url), '/');
            $squash = fn (string $s) => strtolower((string) preg_replace('/[\s\/]+/', '', $s));
            // Image-only links (a linked logo) and labels that already show the address stay as they are.
            if ($url === '' || $url[0] === '#' || $bare === '' || $label === '' || str_contains($squash($label), $squash($bare))) {
                return $m[3];
            }
            return $m[3] . ' (' . htmlspecialchars(str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:') ? $bare : $url, ENT_QUOTES, 'UTF-8') . ')';
        }, $html) ?? $html;
        return Mime::htmlToText($html);
    }

    public function assetUrl(string $path): string
    {
        return $this->assetBaseUrl . '/signature-assets/' . rawurlencode(basename($path)) . '?v=' . substr(md5_file($path) ?: '0', 0, 8);
    }

    public function assetPath(string $file): ?string
    {
        $name = basename($file);
        if (!preg_match('/^[A-Za-z0-9._-]+\.(png|jpe?g|gif|webp|svg)$/i', $name)) {
            return null;
        }
        $path = $this->assetDir . '/' . $name;
        return is_file($path) ? $path : null;
    }
}
