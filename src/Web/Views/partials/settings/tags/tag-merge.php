<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagEditorTag;

/**
 * The tag editor's Merge Into step, rendered into `#ctx-dialog-anchor` in place of the editor.
 *
 * A merge moves every assignment and link of the tag onto the chosen one and deletes it, so
 * the step says what moves before the button does it. Back returns to the editor.
 *
 * @param TagEditorTag $editor the tag being merged away
 * @param list<array{id: int, label: string}> $targets the tags it can merge into
 * @param string $error why the last merge was refused
 * @param string $csrfToken
 */

/** @var TagEditorTag $editor */
/** @var list<array{id: int, label: string}> $targets */
/** @var string $error */
/** @var string $csrfToken */
$tag = $editor->tag;
$links = count($editor->links);
$combo = [
    'name' => 'target_id',
    'value' => '',
    'placeholder' => 'Choose…',
    'options' => array_map(static fn(array $target): array => ['value' => (string) $target['id'], 'label' => $target['label']], $targets),
];
/** @var string $chipHtml the tag's chip, from TitleTagChip, which escapes what it is given */
$chipHtml = TitleTagChip::render($tag);
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="ttag-merge-title">
        <div class="modal-header">
            <?= ModalChrome::titleHtml('<span class="ttag-editor-tag">' . $chipHtml . '</span>Merge into another tag', id: 'ttag-merge-title') ?>
            <?= ModalChrome::help(HelpDialog::MergeTag, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <form class="modal-form" hx-post="/ui/tags/editor/<?= (int) $tag->id ?>/merge" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML" method="post">
            <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
            <div class="modal-body modal-form-grid modal-form-grid--described modal-form-grid--balanced">
                <p class="ttag-dialog-lead">
                    The <?= ViewEscape::escape(CountFormatter::withNoun($editor->titleCount, 'title', 'titles')) ?> and <?= ViewEscape::escape(CountFormatter::withNoun($links, 'connection link', 'connection links')) ?> of <?= ViewEscape::name($tag->label) ?> move to the tag you choose, and <?= ViewEscape::name($tag->label) ?> is deleted. Rules, safety policies, saved filters, and styles that use it use that tag instead, and each Both Ways link then adds its connection tag to its connection’s titles that have the merged tag. This cannot be undone.
                </p>
                <div class="modal-form-row">
                    <div class="modal-form-key"><span class="modal-form-label">Merge Into</span></div>
                    <div class="modal-form-control">
                        <div class="ttag-editor-combo" data-combo="<?= ViewEscape::jsonAttribute($combo) ?>"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer modal-footer--split">
                <button type="button" class="btn btn--ghost" hx-get="/partials/tags/editor?id=<?= (int) $tag->id ?>"
                        hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"><?= Icon::Back->html() ?> Back</button>
                <div class="modal-footer__actions">
                    <?php if ($error !== ''): ?><?= InlineStatus::error($error) ?><?php endif; ?>
                    <button type="submit" class="btn btn--danger btn--cut"<?= ValueTitle::attribute('Merge and Delete ' . $tag->label) ?>><span class="btn__cut">Merge and Delete <?= ViewEscape::name($tag->label) ?></span></button>
                </div>
            </div>
        </form>
    </div>
</div>
