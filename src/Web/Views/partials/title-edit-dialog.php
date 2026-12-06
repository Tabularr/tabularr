<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaManager\Models\MediaManagerTitleField;
use App\MediaManager\Models\MediaManagerTitleFieldKind;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Badge;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Edit Title dialog of one title in one Sonarr or Radarr connection.
 *
 * It renders the rows the connection's editor describes, in its order, and holds no Sonarr or
 * Radarr switch. The controls carry no `name`, so a Save posts `_csrf` and the `changes` JSON
 * that app/title-edit-modal writes from the changed fields, and the commit waits until
 * `changes` is filled. See docs/MEDIA_MANAGER_TITLE_EDIT.md "The rows" and "Save".
 *
 * Variables injected by {@see \App\Web\Controllers\TitleActionController::editDialogPartial()}:
 * @param int $mediaTitleId
 * @param int $connectionId
 * @param string $titleName
 * @param string $titlePath the title's folder here, which Move Title and Delete Title address
 * @param string $connectionName empty when the connection does not hold the title
 * @param ModalArt|null $art the title's artwork for the header, null for the plain header
 * @param MediaManagerTitleForm|null $form null when the connection could not answer
 * @param string $loadError why the form is missing
 * @param bool $hasAutoTagRules the connection has stored rules that can change the tags
 * @param string $readOnlyReason why Move Title and Delete Title are refused, or empty
 * @param string $csrfToken
 */

$mediaTitleId = Cast::toInt($mediaTitleId ?? 0);
$connectionId = Cast::toInt($connectionId ?? 0);
$titleName = Cast::toString($titleName ?? '');
$titlePath = Cast::toString($titlePath ?? '');
$connectionName = Cast::toString($connectionName ?? '');
$art = ($art ?? null) instanceof ModalArt ? $art : null;
/** @var MediaManagerTitleForm|null $form */
$form = ($form ?? null) instanceof MediaManagerTitleForm ? $form : null;
$loadError = Cast::toString($loadError ?? '');
$hasAutoTagRules = (bool) ($hasAutoTagRules ?? false);
$readOnlyReason = Cast::toString($readOnlyReason ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');

require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
/** @var callable(string): string $showHostPath */

$caption = $connectionName === '' ? $titleName : $titleName . ' in ' . $connectionName;
$refusedAttributes = $readOnlyReason === '' ? [] : ['disabled' => true, 'data-tooltip' => $readOnlyReason];
// Move Title is an action of the whole dialog, so it stands in the footer after Cancel, and only
// while the connection holds a path for the title and Tabularr knows its folder here.
$movable = $titlePath !== '' && $form !== null && array_any($form->fields, static fn(MediaManagerTitleField $field): bool => $field->kind === MediaManagerTitleFieldKind::Path);
$attributes = static function (array $attributes): string {
    $html = '';
    foreach ($attributes as $name => $value) {
        $html .= ' ' . ViewEscape::escape((string) $name) . ($value === true ? '' : '="' . ViewEscape::escape(Cast::toString($value)) . '"');
    }

    return $html;
};
$fieldId = static fn(MediaManagerTitleField $field): string => 'title-edit-field-' . $field->key;
?>
<div class="modal-backdrop"
     data-title-edit-dialog
     data-media-title-id="<?= ViewEscape::escape($mediaTitleId) ?>"
     data-connection-id="<?= ViewEscape::escape($connectionId) ?>"
     data-title-path="<?= ViewEscape::path($titlePath) ?>">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="title-edit-dialog-heading">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title('Edit Title', Icon::EditItem, id: 'title-edit-dialog-heading');
            $artActionsHtml = ModalChrome::help(HelpDialog::EditTitle, $helpTopics ?? null) . ModalChrome::close(attributes: ['data-title-edit-dialog-close' => true]);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <div class="modal-header__main modal-header__main--icon">
                    <?= ModalChrome::titleIcon(Icon::EditItem) ?>
                    <?= ModalChrome::title('Edit Title', id: 'title-edit-dialog-heading') ?>
                    <p class="modal-header__subtitle"><?= ViewEscape::escape($caption) ?></p>
                </div>
                <?= ModalChrome::help(HelpDialog::EditTitle, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-title-edit-dialog-close' => true]) ?>
            </div>
        <?php endif; ?>
        <form class="modal-form"
              hx-post="/ui/title/<?= $mediaTitleId ?>/edit?connection_id=<?= $connectionId ?>"
              hx-swap="none"
              data-title-edit-form
              method="post" data-commit-when-changed>
            <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
            <input type="hidden" name="changes" value="" data-title-edit-changes>
            <div class="modal-body">
                <?= $readOnlyReason !== '' ? LibraryAccessLink::callout('Move Title and Delete Title are off') : '' ?>
                <div class="title-edit-results" data-title-edit-results></div>
                <?php if ($form === null): ?>
                    <?= InlineStatus::error($loadError === '' ? 'The connection did not answer.' : $loadError) ?>
                <?php else: ?>
                    <div class="modal-form-grid modal-form-grid--described">
                        <?php foreach ($form->fields as $field): ?>
                            <?php
                            $id = $fieldId($field);
                            $editable = $field->isEditable();
                            $control = [
                                'id'                   => $id,
                                'data-title-edit-field' => $field->key,
                                'data-title-edit-kind' => $field->kind->value,
                                'aria-describedby'     => $id . '-desc',
                            ];
                            if (!$editable) {
                                $control['disabled'] = true;
                            }
                            ?>
                            <div class="field modal-form-row <?= $field->kind === MediaManagerTitleFieldKind::Toggle ? 'modal-form-row--check modal-form-row--switch' : '' ?>" data-title-edit-row="<?= ViewEscape::escape($field->key) ?>">
                                <div class="modal-form-key">
                                    <?php if ($field->kind === MediaManagerTitleFieldKind::Choice): ?>
                                        <label class="modal-form-label" for="<?= ViewEscape::escape($id) ?>"><?= ViewEscape::escape($field->label) ?></label>
                                    <?php else: ?>
                                        <span class="modal-form-label" id="<?= ViewEscape::escape($id) ?>-label"><?= ViewEscape::escape($field->label) ?></span>
                                    <?php endif; ?>
                                    <p class="modal-form-desc" id="<?= ViewEscape::escape($id) ?>-desc"><?= ViewEscape::escape($field->description) ?></p>
                                </div>
                                <div class="modal-form-control">
                                    <?php if ($field->kind === MediaManagerTitleFieldKind::Toggle): ?>
                                        <?= ToggleSwitch::html(
                                            $field->value === true,
                                            $control + [
                                                'aria-labelledby' => $id . '-label',
                                                'data-initial'    => $field->value === true ? '1' : '0',
                                            ],
                                            small: true,
                                        ) ?>
                                    <?php elseif ($field->kind === MediaManagerTitleFieldKind::Choice): ?>
                                        <?php
                                        $current = is_string($field->value) ? $field->value : '';
                                        $known = in_array($current, array_map(static fn($option): string => $option->value, $field->options), true);
                                        ?>
                                        <select class="control"<?= $attributes($control + ['data-initial' => $current]) ?>>
                                            <?php if (!$known): ?>
                                                <option value="" selected>Choose…</option>
                                            <?php endif; ?>
                                            <?php foreach ($field->options as $option): ?>
                                                <option value="<?= ViewEscape::escape($option->value) ?>"<?= $option->value === $current ? ' selected' : '' ?>><?= ViewEscape::escape($option->label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php elseif ($field->kind === MediaManagerTitleFieldKind::Path): ?>
                                        <?php $appPath = is_string($field->value) ? $field->value : ''; ?>
                                        <?php
                                        // The path takes the read-only look of a field with a lock, because only
                                        // Move Title, in the footer, changes it. The field has no name, so it never posts.
                                        ?>
                                        <div class="control-affix control-affix--readonly title-edit-path">
                                            <input type="text" class="control control--mono" value="<?= ViewEscape::escape($showHostPath($appPath)) ?>" readonly aria-labelledby="<?= ViewEscape::escape($id) ?>-label"<?= ValueTitle::attribute($showHostPath($appPath)) ?>>
                                            <span class="control-affix__lock" role="img" aria-label="Read only" data-tooltip="Read only"><?= Icon::Locked->html() ?></span>
                                        </div>
                                        <?php if ($field->detail !== null): ?>
                                            <p class="field-help">Folder here: <?= ViewEscape::shownPath($showPath($field->detail)) ?></p>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <div class="title-edit-tags" aria-labelledby="<?= ViewEscape::escape($id) ?>-label" data-title-edit-tags-list>
                                            <?php foreach ($field->options as $tag): ?><?= Badge::html($tag->label, small: true, attributes: ['data-title-edit-tag' => $tag->value]) ?><?php endforeach; ?>
                                            <?php if ($field->options === []): ?>
                                                <span class="field-help" data-title-edit-no-tags>No tags</span>
                                            <?php endif; ?>
                                        </div>
                                        <button type="button" class="btn" data-title-edit-tags>
                                            <?= Icon::TitleTags->html() ?>
                                            Edit Title Tags
                                        </button>
                                        <?php if ($hasAutoTagRules): ?>
                                            <?= InlineStatus::html(
                                                'Auto tagging rules in ' . $connectionName . ' can change this title\'s tags when you save.',
                                                small: true,
                                                icon: Icon::StatusInfo,
                                            ) ?>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($field->disabledReason !== null && $field->kind->isWritable()): ?>
                                        <p class="field-help"><?= ViewEscape::escape($field->disabledReason) ?></p>
                                    <?php endif; ?>
                                    <?= InlineStatus::html('', small: true, attributes: ['role' => 'alert', 'data-title-edit-error' => $field->key]) ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer modal-footer--split">
                <button type="button" class="btn btn--danger" data-title-edit-delete<?= $attributes($refusedAttributes) ?>>
                    <?= Icon::DeleteItem->html() ?>
                    Delete Title
                </button>
                <div class="modal-footer__actions">
                    <?= InlineStatus::html('', small: true, attributes: ['role' => 'alert', 'data-title-edit-status' => true]) ?>
                    <button type="button" class="btn btn--ghost" data-title-edit-dialog-close><?= $form === null ? 'Close' : 'Cancel' ?></button>
                    <?php if ($movable): ?>
                        <button type="button" class="btn btn--ghost" data-title-edit-move<?= $attributes($refusedAttributes) ?>>
                            <?= Icon::MoveTo->html() ?>
                            Move Title
                        </button>
                    <?php endif; ?>
                    <?php if ($form !== null): ?>
                        <button type="submit" class="btn btn--primary" disabled>
                            <?= Icon::Save->html() ?>
                            Save
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>
</div>
