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
        $text ??= Mime::htmlToText($html);
        $body = rtrim((string) ($compose['body'] ?? ''));
        $compose['body'] = $body . "\n\n-- \n" . $text;
        $compose['html'] ??= null;
        if ($html === null) {
            if ($compose['html'] !== null) {
                $compose['html'] .= '<br><br>-- <br>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
            }
            return $compose;
        }
        // An HTML signature turns a plain-text message into text + HTML, so the signature renders.
        $compose['html'] ??= '<div>' . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')) . '</div>';

        foreach ($sig['images'] as $key => $file) {
            $path = $this->assetPath((string) $file);
            if ($path === null) {
                $html = str_replace('cid:' . $key, '', $html);
                continue;
            }
            if ($sig['images_mode'] === 'embed') {
                $cid = $key . '.' . bin2hex(random_bytes(6)) . '@sig';
                $html = str_replace('cid:' . $key, 'cid:' . $cid, $html);
                $compose['inline'][] = ['cid' => $cid, 'name' => basename($path),
                    'mime' => Mime::guessMime($path), 'data' => (string) file_get_contents($path)];
            } else {
                $html = str_replace('cid:' . $key, htmlspecialchars($this->assetUrl($path), ENT_QUOTES, 'UTF-8'), $html);
            }
        }
        $compose['html'] .= '<br><br>' . $html;
        return $compose;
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
