<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MetadataChoicesDialog;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Metadata Choices of one title or of a selection.
 *
 * The Episode Order of one series is no field: it shows the order Tabularr numbers the series by,
 * beside Open in Episode Matching, which opens the series' card there in the same tab, because a
 * series' order is changed only on its card. A series that no view of Episode Matching lists shows
 * why under it in place of the button. A selection keeps an Episode Order field for all its series.
 *
 * Each field posts its choice, and a touched one draws What Changes again with the line under each
 * field. The last line of the body says once where the defaults come from, which the lines leave out. Save waits until something differs. app/metadata-choices sets every field to Use Default and
 * refreshes the page after a save.
 *
 * @var MetadataChoicesDialog $dialog
 * @var ModalArt|null $art The title's artwork when the dialog covers one title, else null.
 * @var string $csrfToken
 */

/** @var MetadataChoicesDialog $dialog */
$csrfToken = Cast::toString($csrfToken ?? '');
$art = ($art ?? null) instanceof ModalArt ? $art : null;
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="metadata-choices-heading">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title('Metadata Choices', Icon::MetadataChoices, id: 'metadata-choices-heading');
            $artActionsHtml = ModalChrome::help(HelpDialog::MetadataChoices, $helpTopics ?? null) . ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <div class="modal-header__main modal-header__main--icon">
                    <?= ModalChrome::titleIcon(Icon::MetadataChoices) ?>
                    <?= ModalChrome::title('Metadata Choices', id: 'metadata-choices-heading') ?>
                    <p class="modal-header__subtitle"><?= ViewEscape::escape($dialog->caption) ?></p>
                </div>
                <?= ModalChrome::help(HelpDialog::MetadataChoices, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
            </div>
        <?php endif; ?>
        <form class="modal-form" id="metadata-choices-form"
              hx-post="/partials/ctx-dialog/metadata-choices"
              hx-swap="none"
              method="post" data-commit-when-changed>
            <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
            <input type="hidden" name="title_ids" value="<?= ViewEscape::escape(implode(',', $dialog->titleIds)) ?>">
            <div class="modal-body">
                <div class="modal-form-grid modal-form-grid--described">
                    <?php foreach ($dialog->fields as $field): ?>
                        <?php if (isset($field['shown'])): ?>
                            <?php // The episode order of one series is shown, not set, beside the button that opens its card.?>
                            <div class="field modal-form-row">
                                <div class="modal-form-key">
                                    <span class="modal-form-label"><?= ViewEscape::escape($field['label']) ?></span>
                                    <?php if ($field['description'] !== ''): ?>
                                        <p class="modal-form-desc"><?= OptionName::marked($field['description']) ?></p>
                                    <?php endif; ?>
                                </div>
                                <div class="modal-form-control">
                                    <div class="metadata-choices-order">
                                        <span><?php if ($field['shown']['name'] === ''): ?><?= ViewEscape::escape(MetadataChoicesDialog::NO_ORDER) ?><?php else: ?><span class="option-name"><?= ViewEscape::name($field['shown']['name']) ?></span><?= $field['shown']['from'] !== '' ? ' (' . ViewEscape::escape($field['shown']['from']) . ')' : '' ?><?php endif; ?></span>
                                        <?php if ($field['shown']['url'] !== ''): ?>
                                            <a class="btn btn--sm" href="<?= ViewEscape::escape($field['shown']['url']) ?>" data-tooltip="<?= ViewEscape::escape($field['shown']['tooltip']) ?>"><?= Icon::EpisodeOrder->html('button-icon') ?><?= ViewEscape::escape(EpisodeMatchingPlace::LABEL) ?></a>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($field['shown']['why'] !== ''): ?>
                                        <p class="field-help"><?= ViewEscape::escape($field['shown']['why']) ?></p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <?php
                            $choiceAttribute = 'data-metadata-choice';
                            $choiceValue = $choiceName = $field['part'];
                            require __DIR__ . '/metadata-choice-field.php';
                            ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <section class="metadata-choices-changes" aria-labelledby="metadata-choices-changes-heading">
                    <h3 class="modal-form-section" id="metadata-choices-changes-heading">What Changes</h3>
                    <div id="metadata-choices-changes" aria-live="polite"
                         hx-post="/partials/ctx-dialog/metadata-choices/changes"
                         hx-target="this"
                         hx-swap="innerHTML"
                         hx-include="#metadata-choices-form"
                         hx-trigger="change from:#metadata-choices-form delay:150ms"
                         hx-sync="this:replace">
                        <?php
                        $changes = $dialog->changes;
                        $outOfBand = false;
                        require __DIR__ . '/metadata-choices-changes.php';
                        ?>
                    </div>
                </section>
                <p class="field-help"><?= MetadataChoicesDialog::defaultsNoteHtml() ?></p>
            </div>
            <div class="modal-footer modal-footer--split">
                <button type="button" class="btn btn--ghost" data-action="metadata-choices.use-defaults">Use Default for All</button>
                <div class="modal-footer__actions">
                    <?= InlineStatus::html('', small: true, attributes: ['role' => 'alert', 'data-metadata-choices-status' => true]) ?>
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <button type="submit" class="btn btn--primary" disabled>
                        <?= Icon::Save->html() ?>
                        Save
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
