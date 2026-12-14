<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TitleTag;
use App\Web\Presenters\Badge;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagEditorTag;

/**
 * The tag editor's Titles line: how many titles carry the tag and where they come from. A
 * link action answers with it out of band, because linking and unlinking change it.
 *
 * @param TagEditorTag $editor
 * @param bool $outOfBand whether it rides a link action's answer
 */

/** @var TagEditorTag $editor */
$outOfBand = (bool) ($outOfBand ?? false);
$byConnection = [];
foreach ($editor->links as $link) {
    $byConnection[$link->connectionName] = ($byConnection[$link->connectionName] ?? 0) + $link->titleCount;
}
$sources = [];
foreach ($byConnection as $connectionName => $count) {
    if ($count > 0) {
        $sources[] = CountFormatter::format($count) . ' from ' . $connectionName;
    }
}
if ($editor->ruleTitleCount > 0) {
    $sources[] = CountFormatter::format($editor->ruleTitleCount) . ' from rules';
}
if ($editor->manualTitleCount > 0) {
    $sources[] = CountFormatter::format($editor->manualTitleCount) . ' added by hand';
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
