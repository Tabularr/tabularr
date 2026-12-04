<?php
// Fixture for CheckedViewRendererTest: help a view builds at render time into a native title.
$message = implode(' ', ['The', 'server', 'said', 'no']);
?>
<table><tr><td><button type="button"<?= ' title="' . htmlspecialchars($message) . '"' ?>>Retry</button></td></tr></table>
