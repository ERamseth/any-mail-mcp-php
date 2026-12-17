<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Account;
use AnyMailMcp\Http;
use AnyMailMcp\Mail\Mime;
use AnyMailMcp\Mail\Signature;

/**
 * Signature editor for one mailbox. Admins edit the mailbox signature (text, optional HTML, optional logo);
 * everyone who uses the mailbox can set a personal signature that replaces it in their own e-mails.
 *
 * The logo is stored in <data>/signature-assets/ and referenced in the HTML as "cid:logo". Replaced logos are kept:
 * e-mails already sent (and signatures copied into mail apps) still link to them.
 */
final class Signatures
{
    /** A line with only this splits pasted HTML into variants (still accepted when saving a variant). */
    public const NEXT = '<!-- next variant -->';
    private const MAX_LOGO_BYTES = 512_000;
    private const MAX_VARIANTS = 30;
    private const LOGO_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    private const LOGO_HTML = '<div style="margin-top:8px"><img src="cid:logo" alt="" height="40" style="height:40px"></div>';

    private readonly string $assetDir;
    private readonly Signature $signature;

    public function __construct(private readonly Ui $ui)
    {
        $this->assetDir = $ui->cfg->dataDir . '/signature-assets';
        $this->signature = new Signature($this->assetDir, $ui->base);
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
            $action = $this->ui->post('action');
            if ($action === 'personal' && $uses) {
                $this->savePersonal($acc);
            }
            if (!$this->ui->isAdmin()) {
                $error = 'Only an admin can change the mailbox signature.';
            } else {
                $error = match ($action) {
                    'variant_save' => $this->saveVariant($acc),
                    'variant_delete' => $this->deleteVariant($acc),
                    'variant_undo' => $this->undoDelete($acc),
                    default => $this->saveSettings($acc), // logo and image mode (also the old single form)
                };
            }
        }
        if ($this->ui->isAdmin() && isset($_GET['edit'])) {
            $this->editor($acc, $error);
        }
        $sig = $acc['signature']; // every POST that changes it redirects, so $acc is still current
        $logo = $this->logoUrl($sig);
        $personal = $this->ui->user()['signatures'][$email] ?? null;
        $undo = $this->ui->session->get('sig_undo');
        $this->ui->page('Signature – ' . $email, 'signature', [
            'acc' => $acc, 'sig' => $sig, 'error' => $error, 'isAdmin' => $this->ui->isAdmin(), 'uses' => $uses,
            'logoUrl' => $logo,
            'variants' => array_map(fn ($v) => ['preview' => $this->preview($v, $sig)] + $v, self::variants($sig)),
            'undo' => is_array($undo) && ($undo['email'] ?? null) === $email,
            'personal' => $personal,
            'personalPreview' => $personal !== null ? $this->preview($personal, $sig) : null,
        ], $error ? 400 : 200);
    }

    /** All variants of a mailbox signature, also when it is stored as a single text/html signature. @return list<array{text: ?string, html: ?string}> */
    public static function variants(array $sig): array
    {
        if ($sig['variants'] !== []) {
            return array_map(fn ($v) => ['text' => $v['text'] ?? null, 'html' => $v['html'] ?? null], $sig['variants']);
        }
        return $sig['text'] !== null || $sig['html'] !== null ? [['text' => $sig['text'], 'html' => $sig['html']]] : [];
    }

    private function back(array $acc): never
    {
        $this->ui->redirect('/admin/signature?email=' . rawurlencode($acc['email']));
    }

    private function postedText(): string
    {
        return trim(str_replace("\r\n", "\n", $this->ui->post('text')));
    }

    /** The posted or requested position of a variant in $list, or null if there is none. */
    private static function index(string $s, array $list): ?int
    {
        return ctype_digit($s) && isset($list[(int) $s]) ? (int) $s : null;
    }

    /** Editor page for one variant (?edit=<index> or ?edit=new, optionally &copy=<index>). */
    private function editor(array $acc, ?string $error): never
    {
        $sig = $acc['signature'];
        $list = self::variants($sig);
        $edit = (string) $_GET['edit'];
        $index = self::index($edit, $list);
        if ($index === null && $edit !== 'new') {
            $this->back($acc);
        }
        $from = self::index((string) ($_GET['copy'] ?? ''), $list);
        $copy = $from !== null ? $list[$from] : null;
        $variant = $index !== null ? $list[$index] : ($copy ?? ['text' => null, 'html' => $this->starter($acc)]);
        if ($error !== null) { // keep what was typed
            $variant = ['html' => $this->ui->post('html'), 'text' => $this->ui->post('text')];
        }
        $title = $index !== null ? (count($list) > 1 ? 'Edit variant ' . ($index + 1) : 'Edit signature') : ($copy !== null ? 'New variant (copy)' : 'New variant');
        $this->ui->page($title . ' – ' . $acc['email'], 'signature-edit', [
            'acc' => $acc, 'error' => $error, 'index' => $index, 'variant' => $variant,
            'logoUrl' => $this->logoUrl($sig), 'count' => count($list),
        ], $error ? 400 : 200);
    }

    /** A first signature to start from: name, mailbox name and logo. */
    private function starter(array $acc): string
    {
        $e = Http::e(...);
        $name = (string) ($this->ui->user()['name'] ?? '');
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#333333">'
            . '<strong>' . $e($name !== '' ? $name : 'Your name') . '</strong><br>' . $e($acc['name'] ?: $acc['email']) . '<br>'
            . '<a href="mailto:' . $e($acc['email']) . '" style="color:#1a73e8;text-decoration:none">' . $e($acc['email']) . '</a></div>';
        if (isset($acc['signature']['images']['logo'])) {
            $html .= self::LOGO_HTML;
        }
        return $html;
    }

    /** @return ?string error message, null on success (then redirects) */
    private function saveVariant(array $acc): ?string
    {
        $list = self::variants($acc['signature']);
        $index = self::index($this->ui->post('index'), $list);
        $images = $acc['signature']['images'];
        $html = $this->cleanHtml($this->ui->post('html'), $images);
        $text = $this->ui->post('text_mode') === 'custom' ? $this->postedText() : '';
        if ($html === '' && $text !== '') {
            $html = self::buildHtml($text, isset($images['logo']));
        }
        if (trim(strip_tags($html, '<img>')) === '') {
            return 'The signature is empty.';
        }
        // Pasted HTML with separators becomes several variants.
        $new = array_map(fn ($h) => ['text' => null, 'html' => $h], array_values(array_filter(self::split($html), fn ($h) => $h !== '')));
        $new[0]['text'] = $text !== '' ? $text : null;
        if ($index !== null) {
            array_splice($list, $index, 1, $new);
        } else {
            array_push($list, ...$new);
        }
        if (count($list) > self::MAX_VARIANTS) {
            return 'At most ' . self::MAX_VARIANTS . ' variants.';
        }
        $this->store($acc['email'], $list);
        $this->ui->session->set('sig_undo', null);
        $this->ui->session->flash('ok', count($list) > 1
            ? 'Saved. ' . count($list) . ' variants – one is picked at random for each e-mail.'
            : 'Signature saved. It is added to new e-mails, replies and forwards from ' . $acc['email'] . '.');
        $this->back($acc);
    }

    private function deleteVariant(array $acc): ?string
    {
        $list = self::variants($acc['signature']);
        $index = self::index($this->ui->post('index'), $list);
        if ($index === null) {
            return 'This variant does not exist any more.';
        }
        $this->ui->session->set('sig_undo', ['email' => $acc['email'], 'index' => $index, 'variant' => $list[$index]]);
        array_splice($list, $index, 1);
        $this->store($acc['email'], $list);
        $this->ui->session->flash('ok', $list === [] ? 'Signature deleted – e-mails from this mailbox have no signature now.' : 'Variant deleted.');
        $this->back($acc);
    }

    private function undoDelete(array $acc): ?string
    {
        $undo = $this->ui->session->get('sig_undo');
        if (!is_array($undo) || ($undo['email'] ?? null) !== $acc['email']) {
            return 'Nothing to undo.';
        }
        $list = self::variants($acc['signature']);
        array_splice($list, min((int) $undo['index'], count($list)), 0, [$undo['variant']]);
        $this->store($acc['email'], $list);
        $this->ui->session->set('sig_undo', null);
        $this->ui->session->flash('ok', 'Restored.');
        $this->back($acc);
    }

    /**
     * Writes the variants back: one variant as plain text/html, several as a rotation.
     * Images and image mode stay as stored unless given.
     */
    private function store(string $email, array $list, ?array $images = null, ?string $mode = null): void
    {
        $this->ui->cfg->updateAccount($email, function (array $raw) use ($email, $list, $images, $mode): array {
            $old = Account::normalize($raw + ['email' => $email])['signature'];
            $raw['signature'] = [
                'text' => count($list) === 1 ? $list[0]['text'] : null,
                'html' => count($list) === 1 ? $list[0]['html'] : null,
                'variants' => count($list) > 1 ? $list : [],
                'images' => $images ?? $old['images'],
                'images_mode' => $mode ?? $old['images_mode'],
            ];
            return $raw;
        });
    }

    /**
     * Turns what the visual editor sends back into e-mail HTML: logo URLs become cid:logo again,
     * scripts and event handlers are dropped.
     */
    private function cleanHtml(string $html, array $images): string
    {
        $html = trim(str_replace("\r\n", "\n", $html));
        foreach ($images as $key => $file) {
            $html = preg_replace('~(?:https?:)?//[^"\'\s>]*/signature-assets/' . preg_quote(rawurlencode(basename((string) $file)), '~') . '(?:\?v=[0-9a-f]+)?~', 'cid:' . $key, $html) ?? $html;
        }
        $html = preg_replace('~<(script|style|iframe|object|embed|form)\b.*?(</\1>|$)~is', '', $html) ?? $html;
        $html = preg_replace('~\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $html) ?? $html;
        return preg_replace('~(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2~i', '$1=$2#$2', $html) ?? $html;
    }

    /** The signed-in person's own signature for this mailbox; empty fields go back to the mailbox signature. */
    private function savePersonal(array $acc): never
    {
        $text = $this->postedText();
        $html = trim(str_replace("\r\n", "\n", $this->ui->post('html')));
        $old = $this->ui->user()['signatures'][$acc['email']] ?? null;
        if ($old !== null && in_array($html, [self::buildHtml((string) $old['text'], true), self::buildHtml((string) $old['text'], false)], true)) {
            $html = ''; // it was built from the old text, not written by the person: build it again
        }
        if ($html === '' && $text !== '' && $this->ui->post('with_logo') !== '' && isset($acc['signature']['images']['logo'])) {
            $html = self::buildHtml($text, true);
        }
        $this->ui->users->setSignature($this->ui->userId(), $acc['email'], $text !== '' ? $text : null, $html !== '' ? $html : null);
        $this->ui->session->flash('ok', $text === '' && $html === ''
            ? 'Personal signature removed – your e-mails use the mailbox signature again.'
            : 'Your personal signature is saved. It is used in e-mails you write from ' . $acc['email'] . ' with Claude or ChatGPT.');
        $this->back($acc);
    }

    private static function buildHtml(string $text, bool $logo): string
    {
        return '<div>' . Mime::textToHtml($text) . '</div>' . ($logo ? self::LOGO_HTML : '');
    }

    /** Logo upload/removal and link-or-embed. Also accepts the old one-form post (text + html + logo). @return ?string error */
    private function saveSettings(array $acc): ?string
    {
        $old = $acc['signature'];
        $images = $old['images'];
        $upload = $_FILES['logo'] ?? null;
        $added = false;
        if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$stored, $problem] = $this->storeLogo($upload, $acc['email']);
            if ($stored === null) {
                return $problem;
            }
            $added = !isset($images['logo']);
            $images['logo'] = $stored;
        }
        $list = self::variants($old);
        if ($this->ui->post('remove_logo') !== '') {
            unset($images['logo']);
            $list = array_map(fn ($v) => ['text' => $v['text'], 'html' => $v['html'] === null ? null
                : (preg_replace('~<img\b[^>]*cid:logo[^>]*>~i', '', $v['html']) ?? $v['html'])], $list);
        }
        $text = $this->postedText();
        $created = $list === [] && $text !== '';
        if ($created) { // old single form, or first save with text
            $html = trim($this->ui->post('html'));
            $list = [['text' => $text, 'html' => $html !== '' ? $html : (isset($images['logo']) ? self::buildHtml($text, true) : null)]];
        }
        $this->store($acc['email'], $list, $images, $this->ui->post('images_mode') === 'embed' ? 'embed' : 'link');
        $this->ui->session->flash('ok', match (true) {
            $created => 'Signature saved.',
            $added && $list !== [] => 'Logo saved. Add it to a signature with the "Logo" button in the editor.',
            default => 'Saved.',
        });
        $this->back($acc);
    }

    /** @return list<string> the parts of a field split at lines with only self::NEXT (one part without it) */
    public static function split(string $value): array
    {
        $value = str_replace("\r\n", "\n", $value);
        $parts = preg_split('/^[ \t]*' . preg_quote(self::NEXT, '/') . '[ \t]*$/m', $value) ?: [$value];
        return array_map('trim', $parts);
    }

    private function logoUrl(array $sig): ?string
    {
        $logo = isset($sig['images']['logo']) ? $this->signature->assetPath($sig['images']['logo']) : null;
        return $logo !== null ? $this->signature->assetUrl($logo) : null;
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

    /** HTML preview with images pointing to their public URLs. CSP blocks scripts, so the admin's own HTML is safe to show. */
    private function preview(array $variant, array $sig): ?string
    {
        $html = $variant['html'] ?? null;
        if ($html === null) {
            return $variant['text'] !== null ? Mime::textToHtml($variant['text']) : null;
        }
        return $this->signature->linkImages($html, $sig['images']);
    }
}
