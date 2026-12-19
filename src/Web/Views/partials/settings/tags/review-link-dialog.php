<?php

declare(strict_types=1);

use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncDirection;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\ViewEscape;

/**
 * The Link to dialog of one review row, rendered into `#ctx-dialog-anchor`.
 *
 * The user picks the tag here the app tag links to, in place of the one the sync resolved.
 * The choice starts on that resolved tag when it exists. The form posts the open pane's
 * state, so the answer is that pane again. A refusal answers with this dialog and its reason.
 *
 * @param TagSyncConnection|null $connection
 * @param TagSyncPlanRow|null $row
 * @param list<array{id: int, label: string}> $tags every tag not archived
 * @param string $loadError why the row could not be shown
 * @param string $error why the link was refused
 * @param string $csrfToken
 */

$connection = ($connection ?? null) instanceof TagSyncConnection ? $connection : null;
$row = ($row ?? null) instanceof TagSyncPlanRow ? $row : null;
/** @var list<array{id: int, label: string}> $tags */
$tags = is_array($tags ?? null) ? $tags : [];
$loadError = is_string($loadError ?? null) ? $loadError : '';
$error = is_string($error ?? null) ? $error : '';
$csrfToken = is_string($csrfToken ?? null) ? $csrfToken : '';
$options = [['value' => '', 'label' => 'Choose a Tag…']];
foreach ($tags as $tag) {
    $options[] = ['value' => (string) $tag['id'], 'label' => $tag['label']];
}
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="ttag-link-title">
        <div class="modal-header">
            <?= ModalChrome::titleHtml(($connection === null ? '' : ServiceMark::html($connection->type, 'sm')) . ($row === null ? 'Link to a tag here' : 'Link ' . ViewEscape::name($row->remoteName)), id: 'ttag-link-title') ?>
            <?= ModalChrome::help(HelpDialog::LinkTag, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <?php if ($connection === null || $row === null): ?>
            <div class="modal-body">
                <?= Callout::html(OptionName::marked($loadError !== '' ? $loadError : 'This connection tag no longer waits for review.'), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
            </div>
        <?php else: ?>
            <form class="modal-form" hx-post="/ui/tags/review" hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML" method="post">
                <input type="hidden" name="action" value="import">
                <input type="hidden" name="rows[]" value="<?= ViewEscape::escape($connection->connectionId . ':' . $row->remoteKey) ?>">
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                <div class="modal-body modal-form-grid modal-form-grid--described modal-form-grid--balanced">
                    <div class="modal-form-row">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="ttag-link-tag-input">Tag Here</label>
                            <p class="modal-form-desc">Every title that carries <?= ViewEscape::name($row->remoteName) ?> in <?= ViewEscape::name($connection->name) ?> gets this tag.<?php if ($connection->settings->direction === TagSyncDirection::Both): ?>
                                The link runs both ways, so <?= ViewEscape::name($connection->name) ?> also gets <?= ViewEscape::name($row->remoteName) ?> on each of its titles that has this tag here.<?php endif; ?></p>
                        </div>
                        <div class="modal-form-control">
                            <div id="ttag-link-tag" data-combo="<?= ViewEscape::jsonAttribute([
                                'name' => 'link_to_tag_id',
                                'options' => $options,
                                'value' => $row->tagId === null ? '' : (string) $row->tagId,
                                'placeholder' => 'Choose a Tag…',
                            ]) ?>"></div>
                        </div>
                    </div>
                    <?php if ($error !== ''): ?>
                        <?= InlineStatus::error($error) ?>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <button type="submit" class="btn btn--primary"><?= Icon::LinkAppTag->html() ?> Link</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
