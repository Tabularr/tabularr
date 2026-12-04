<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;

/**
 * The raw view of the subtitle preview column: the source's file as the text it holds.
 *
 * @param string|null $text      The file's text in UTF-8, or null when it cannot be read.
 * @param bool        $truncated Whether the text stops before the end of the file.
 */
$text = isset($text) && is_string($text) ? $text : null;
$truncated = ($truncated ?? false) === true;
?>
<?php if ($text === null): ?>
<?= EmptyState::line('The subtitle cannot be read.', Icon::StatusWarning) ?>
<?php else: ?>
<?php if ($truncated): ?>
<p class="sp-raw-note"><?= Icon::StatusInfo->html() ?> The first 2 MB of the subtitle are shown.</p>
<?php endif; ?>
<pre class="sp-raw-text"><?= ViewEscape::escape($text) ?></pre>
<?php endif; ?>
