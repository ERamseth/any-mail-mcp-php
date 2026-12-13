<?php /** @var string $base @var string $context short sentence for this page @var Closure $e */ ?>
<aside class="help-card">
  <div>
    <strong>Need a hand?</strong>
    <p><?= $e($context) ?> Read the <a href="<?= $e($base) ?>/help">step-by-step guide</a> –
    or let <b>sidefyn</b> set it up for you, usually in under an hour.</p>
  </div>
  <a class="button" href="mailto:info@sidefyn.ch?subject=Help%20with%20any-mail-mcp">Ask sidefyn for help</a>
</aside>
