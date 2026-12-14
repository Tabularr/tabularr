<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TitleTag;
use App\Web\Presenters\Badge;
use App\Web\Presenters\TagEditorTitlesLine;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagEditorTag;

/**
 * The tag editor's Titles line: how many titles carry the tag, and for each connection how many
 * titles it holds the tag on and how many changes wait to be sent to it, from
 * {@see TagEditorTitlesLine}. A link action answers with it out of band, because linking and
 * unlinking change it.
 *
 * @param TagEditorTag $editor
 * @param bool $outOfBand whether it rides a link action's answer
 */

/** @var TagEditorTag $editor */
$outOfBand = (bool) ($outOfBand ?? false);
$sources = TagEditorTitlesLine::sources($editor->links);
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
