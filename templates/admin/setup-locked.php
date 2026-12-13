<?php /** @var string $dataDir @var Closure $e */ ?>
<p>Setup was opened more than an hour ago and was not finished, so it locked itself.
This protects a freshly uploaded installation from strangers.</p>
<p>To reopen it for another hour, delete the file <code>admin.php</code> in the data folder
(<code><?= $e($dataDir) ?></code>) with your hosting file manager or FTP, then reload this page.</p>
