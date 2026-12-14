<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TitleTag;
use App\Web\Presenters\Badge;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagEditorTag;

/**
 * The tag editor's Titles line: how many titles carry the tag, and for each connection how many
 * titles it holds the tag on and how many sends wait to reach it. A link action answers with it
 * out of band, because linking and unlinking change it.
 *
 * @param TagEditorTag $editor
 * @param bool $outOfBand whether it rides a link action's answer
 */

/** @var TagEditorTag $editor */
$outOfBand = (bool) ($outOfBand ?? false);
$byConnection = [];
foreach ($editor->links as $link) {
    $byConnection[$link->connectionName]['holds'] = ($byConnection[$link->connectionName]['holds'] ?? 0) + $link->titleCount;
    $byConnection[$link->connectionName]['waits'] = ($byConnection[$link->connectionName]['waits'] ?? 0) + $link->waitingSends;
}
$sources = [];
foreach ($byConnection as $connectionName => $count) {
    if ($count['holds'] === 0 && $count['waits'] === 0) {
        continue;
    }
    $sources[] = $connectionName . ' holds ' . CountFormatter::format($count['holds'])
        . ($count['waits'] > 0 ? ', and ' . CountFormatter::format($count['waits']) . ($count['waits'] === 1 ? ' waits' : ' wait') . ' to be sent' : '');
}
?>
<div id="ttag-editor-titles" class="modal-form-wide ttag-editor-titles"<?= $outOfBand ? ' hx-swap-oob="true"' : '' ?>>
    <span><b><?= ViewEscape::escape(CountFormatter::format($editor->titleCount)) ?></b> <?= ViewEscape::escape(CountFormatter::noun($editor->titleCount, 'title', 'titles')) ?></span>
    <?php foreach ($sources as $source): ?>
        <?= Badge::html($source) ?>
    <?php endforeach; ?>
    <?php if ($editor->titleCount > 0): ?>
        <a class="ttag-editor-link" href="<?= ViewEscape::escape(TitleTag::filterUrl($editor->tag->tagKey)) ?>">Show in library</a>
    <?php endif; ?>
</div>
