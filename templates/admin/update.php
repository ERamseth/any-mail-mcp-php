<?php /** @var array{version: string, url: string, date: ?string} $new @var \AnyMailMcp\Admin\Ui $ui @var Closure $e */ ?>
<div class="alert warn"><b>any-mail-mcp <?= $e($new['version']) ?> is available</b> (you have <?= $e(\AnyMailMcp\McpServer::VERSION) ?>).
<a href="<?= $e($new['url']) ?>" target="_blank" rel="noopener">What's new</a> · <a href="<?= $e($ui->url('/help#updates')) ?>">How to update</a></div>
