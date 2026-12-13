<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Account;
use AnyMailMcp\Mail\Signature;

/**
 * Signature editor for one mailbox. Admins edit the mailbox signature (text, optional HTML, optional logo);
 * everyone who uses the mailbox can set a personal signature that replaces it in their own e-mails.
 *
 * The logo is stored in <data>/signature-assets/ and referenced in the HTML as "cid:logo".
 */
final class Signatures
{
    /** A line with only this splits the text and HTML fields into variants; one is picked at random per e-mail. */
    public const NEXT = '<!-- next variant -->';
    private const MAX_LOGO_BYTES = 512_000;
    private const LOGO_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    private readonly string $assetDir;

    public function __construct(private readonly Ui $ui)
    {
        $this->assetDir = $ui->cfg->dataDir . '/signature-assets';
    }

    public function handle(): never
    {
        $email = strtolower((string) ($_GET['email'] ?? ''));
        $acc = $this->ui->cfg->accounts()[$email] ?? null;
        $uses = in_array($email, $this->ui->user()['mailboxes'], true);
        if ($acc === null || (!$uses && !$this->ui->isAdmin())) {
            $this->ui->message('Not found', 'Unknown mailbox.', 404);
        }
        $error = null;
        if ($this->ui->isPost()) {
            $error = match (true) {
                $this->ui->post('action') === 'personal' && $uses => $this->savePersonal($acc),
                $this->ui->isAdmin() => $this->save($acc),
                default => 'Only an admin can change the mailbox signature.',
            };
        }
        $sig = $this->ui->cfg->accounts()[$email]['signature'];
        $signature = new Signature($this->assetDir, $this->ui->base);
        $logo = isset($sig['images']['logo']) ? $signature->assetPath($sig['images']['logo']) : null;
        $personal = $this->ui->user()['signatures'][$email] ?? null;
        $this->ui->page('Signature – ' . $email, 'signature', [
            'acc' => $acc, 'sig' => $sig, 'error' => $error, 'isAdmin' => $this->ui->isAdmin(), 'uses' => $uses,
            'logoUrl' => $logo !== null ? $signature->assetUrl($logo) : null,
            'previews' => array_values(array_filter(array_map(fn ($v) => $this->preview($v + $sig, $signature),
                $sig['variants'] !== [] ? array_map(fn ($v) => ['text' => $v['text'] ?? null, 'html' => $v['html'] ?? null], $sig['variants']) : [['text' => $sig['text'], 'html' => $sig['html']]]))),
            'personal' => $personal,
            'personalPreview' => $personal !== null ? $this->preview(['text' => $personal['text'], 'html' => $personal['html']] + $sig, $signature) : null,
        ], $error ? 400 : 200);
    }

    /** The signed-in person's own signature for this mailbox; empty fields go back to the mailbox signature. */
    private function savePersonal(array $acc): never
    {
        $text = trim(str_replace("\r\n", "\n", $this->ui->post('text')));
        $html = trim($this->ui->post('html'));
        if ($html === '' && $text !== '' && $this->ui->post('with_logo') !== '' && isset($acc['signature']['images']['logo'])) {
            $html = self::buildHtml($text);
        }
        $this->ui->users->setSignature($this->ui->userId(), $acc['email'], $text !== '' ? $text : null, $html !== '' ? $html : null);
        $this->ui->session->flash('ok', $text === '' && $html === ''
            ? 'Personal signature removed – your e-mails use the mailbox signature again.'
            : 'Your personal signature is saved. It is used in e-mails you write from ' . $acc['email'] . ' with Claude or ChatGPT.');
        $this->ui->redirect('/admin/signature?email=' . rawurlencode($acc['email']));
    }

    private static function buildHtml(string $text): string
    {
        return '<div>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</div>'
            . '<div style="margin-top:8px"><img src="cid:logo" alt="" height="40" style="height:40px"></div>';
    }

    /** @return ?string error message, null on success (then redirects) */
    private function save(array $acc): ?string
    {
        $all = $this->ui->cfg->get('accounts', []);
        $raw = is_array($all[$acc['email']] ?? null) ? $all[$acc['email']] : [];
        $old = Account::normalize($raw + ['email' => $acc['email']])['signature'];

        $texts = self::split(str_replace("\r\n", "\n", $this->ui->post('text')));
        $htmls = self::split($this->ui->post('html'));
        if (count($texts) > 1 && count($htmls) > 1 && count($texts) !== count($htmls)) {
            return 'The text has ' . count($texts) . ' variants, the HTML ' . count($htmls) . '. Use the same number, or only split the HTML.';
        }
        $images = $old['images'];

        $upload = $_FILES['logo'] ?? null;
        if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$stored, $problem] = $this->storeLogo($upload, $acc['email']);
            if ($stored === null) {
                return $problem;
            }
            $images['logo'] = $stored;
        }
        $variants = [];
        for ($i = 0, $n = max(count($texts), count($htmls)); $i < $n; $i++) {
            // One text for several HTML variants: each plain-text version is made from its HTML instead.
            $text = count($texts) === $n ? $texts[$i] : '';
            $html = $htmls[$i] ?? '';
            if ($this->ui->post('remove_logo') !== '') {
                $html = str_replace(['<img src="cid:logo" alt="" height="40" style="height:40px">', 'cid:logo'], '', $html);
            }
            // With a logo but no own HTML: build a simple HTML signature, which the user can then edit.
            if ($html === '' && $text !== '' && isset($images['logo']) && $this->ui->post('remove_logo') === '') {
                $html = self::buildHtml($text);
            }
            if ($text !== '' || $html !== '') {
                $variants[] = ['text' => $text !== '' ? $text : null, 'html' => $html !== '' ? $html : null];
            }
        }
        if ($this->ui->post('remove_logo') !== '') {
            unset($images['logo']);
        }
        $single = count($variants) === 1 ? $variants[0] : ['text' => null, 'html' => null];

        $raw['signature'] = [
            'text' => $single['text'],
            'html' => $single['html'],
            'variants' => count($variants) > 1 ? $variants : [],
            'images' => $images,
            'images_mode' => $this->ui->post('images_mode') === 'embed' ? 'embed' : 'link',
        ];
        $all[$acc['email']] = $raw;
        $this->ui->cfg->set('accounts', $all);
        $this->ui->cfg->save();
        $this->cleanupAssets();
        $this->ui->session->flash('ok', (count($variants) > 1 ? count($variants) . ' signature variants saved – one is picked at random per e-mail. They are added' : 'Signature saved. It is added') . ' to new e-mails, replies and forwards from ' . $acc['email'] . '.');
        $this->ui->redirect('/admin/signature?email=' . rawurlencode($acc['email']));
    }

    /** @return list<string> the parts of a field split at lines with only self::NEXT (one part without it) */
    public static function split(string $value): array
    {
        $value = str_replace("\r\n", "\n", $value);
        $parts = preg_split('/^[ \t]*' . preg_quote(self::NEXT, '/') . '[ \t]*$/m', $value) ?: [$value];
        return array_map('trim', $parts);
    }

    /** @return array{0: ?string, 1: ?string} stored file name, or null and an error text */
    private function storeLogo(array $f, string $email): array
    {
        $fail = fn (string $m) => [null, $m];
        if (($f['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            return $fail('The upload failed. Please try again.');
        }
        if ((int) $f['size'] > self::MAX_LOGO_BYTES) {
            return $fail('The logo is too large (max 500 KB). Use a PNG about twice the size it is shown at, e.g. 300 × 80 px.');
        }
        $info = @getimagesize((string) $f['tmp_name']);
        $ext = $info !== false ? (self::LOGO_TYPES[$info[2]] ?? null) : null;
        if ($ext === null) {
            return $fail('Please upload a PNG, JPEG, GIF or WebP image.');
        }
        if (!is_dir($this->assetDir) && !@mkdir($this->assetDir, 0700, true)) {
            return $fail('Cannot create the folder for signature images.');
        }
        $name = preg_replace('/[^a-z0-9]+/', '-', strtolower($email)) . '-logo-' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file((string) $f['tmp_name'], $this->assetDir . '/' . $name)) {
            return $fail('Cannot store the logo.');
        }
        @chmod($this->assetDir . '/' . $name, 0600);
        return [$name, null];
    }

    /** Deletes uploaded logos no mailbox uses any more (only files this editor created). */
    private function cleanupAssets(): void
    {
        $used = [];
        foreach ($this->ui->cfg->accounts() as $a) {
            foreach ($a['signature']['images'] as $file) {
                $used[basename($file)] = true;
            }
        }
        foreach (glob($this->assetDir . '/*-logo-*.*') ?: [] as $path) {
            if (!isset($used[basename($path)])) {
                @unlink($path);
            }
        }
    }

    /** HTML preview with images pointing to their public URLs. CSP blocks scripts, so the admin's own HTML is safe to show. */
    private function preview(array $sig, Signature $signature): ?string
    {
        $html = $sig['html'] ?? null;
        if ($html === null) {
            return $sig['text'] !== null ? nl2br(htmlspecialchars($sig['text'], ENT_QUOTES, 'UTF-8')) : null;
        }
        foreach ($sig['images'] as $key => $file) {
            $path = $signature->assetPath((string) $file);
            $html = str_replace('cid:' . $key, $path !== null ? htmlspecialchars($signature->assetUrl($path), ENT_QUOTES, 'UTF-8') : '', $html);
        }
        return $html;
    }
}
