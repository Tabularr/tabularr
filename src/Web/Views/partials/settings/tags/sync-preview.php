<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Sync\TagSyncChoices;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncDirection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncSettingsRefusal;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\TagFilterText;
use App\Web\Presenters\TagRemoteName;
use App\Web\Presenters\TagSyncDialogPresenter;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;

/**
 * The preview of one connection's sync: what the plan of the posted settings does to each
 * remote tag, before anything is written.
 *
 * It opens over the settings dialog in `#ttag-sync-preview-layer`, or alone in
 * `#ctx-dialog-anchor` when a card turns the connection on from Off, which `$origin` names.
 * The form carries the settings it was planned with, the row choices staged so far, and the
 * plan's fingerprint. A row action posts the form back with one more choice and redraws the
 * dialog, and the confirm applies the plan it showed. TITLE_TAG_SYNC.md "Preview and
 * application" states both.
 *
 * @param TagSyncConnection $connection
 * @param array<string, mixed> $input the settings the plan was built with
 * @param TagSyncChoices $choices
 * @param TagSyncPlan|null $plan null when the plan could not be built
 * @param array<string, int> $showCounts rows per list filter
 * @param list<array<string, mixed>> $rows the rows of the list filter and search, from {@see TagSyncDialogPresenter::rows()}
 * @param string $show the list filter
 * @param string $search
 * @param string $origin `settings` or `mode`
 * @param string|null $message a refusal or the reason the plan changed
 * @param TagSyncSettingsRefusal|null $refusalReason a typed settings refusal
 * @param bool $stale the message says the plan changed since the preview
 * @param string $csrfToken
 */

/** @var TagSyncConnection $connection */
/** @var array<string, mixed> $input */
/** @var TagSyncChoices $choices */
/** @var string $show */
/** @var string $search */
/** @var string $origin */
/** @var string $csrfToken */
$plan = ($plan ?? null) instanceof TagSyncPlan ? $plan : null;
/** @var array<string, int> $showCounts */
$showCounts = is_array($showCounts ?? null) ? $showCounts : [];
/** @var list<array<string, mixed>> $rows */
$rows = is_array($rows ?? null) ? $rows : [];
$message = is_string($message ?? null) ? $message : null;
$refusalReason = ($refusalReason ?? null) instanceof TagSyncSettingsRefusal ? $refusalReason : null;
$stale = (bool) ($stale ?? false);
$id = $connection->connectionId;
$app = ConnectionTypeCatalog::label($connection->type);
$container = $origin === 'mode' ? '#ctx-dialog-anchor' : '#ttag-sync-preview-layer';
$previewUrl = '/ui/tags/sync/' . $id . '/preview';
$counts = $plan?->counts() ?? ['created' => 0, 'linked' => 0, 'skipped' => 0, 'review' => 0, 'renamed' => 0, 'remote_deleted' => 0, 'archived_in_use' => 0, 'titles' => 0];
$mode = $plan->settings->mode ?? TagSyncMode::Off;
$automatic = $mode === TagSyncMode::Automatic;
$imports = $counts['created'] + $counts['linked'];
$tiles = $automatic
    ? ['New tags' => $counts['created'], 'Linked by name' => $counts['linked'], 'Skipped' => $counts['skipped'], 'Assignments' => $counts['titles']]
    : ['For review' => $counts['review'], 'Skipped' => $counts['skipped']];
$confirmLabel = match (true) {
    $imports > 0 => 'Import ' . CountFormatter::withNoun($imports, 'tag', 'tags'),
    $origin === 'mode' => 'Turn on',
    default => 'Save',
};
$caption = match (true) {
    $imports > 0 => 'Nothing changes until you import.',
    $origin === 'mode' => 'Nothing changes until you turn it on.',
    default => 'Nothing changes until you save.',
};

/**
 * Hidden inputs for a nested value, named as a form posts it.
 */
$hidden = static function (string $name, mixed $value) use (&$hidden): string {
    if (is_array($value)) {
        $html = '';
        foreach ($value as $key => $item) {
            $html .= $hidden($name . '[' . $key . ']', $item);
        }

        return $html;
    }
    $text = is_bool($value) ? ($value ? '1' : '0') : (is_scalar($value) ? (string) $value : '');

    return '<input type="hidden" name="' . ViewEscape::escape($name) . '" value="' . ViewEscape::escape($text) . '">';
};

$pillClass = static fn(string $tone): string => match ($tone) {
    'accent' => 'badge badge--accent',
    'warn' => 'badge badge--warning',
    'muted' => 'badge badge--muted',
    default => 'badge',
};
?>
<div class="modal-backdrop ttag-sync-preview-backdrop" data-modal-dismiss="<?= $origin === 'mode' ? 'dismissCtxDialog' : 'removeModal' ?>">
    <div class="modal-content modal-size--lg ttag-sync-preview" role="dialog" aria-modal="true" aria-labelledby="ttag-preview-title">
        <div class="modal-header">
            <?= ModalChrome::titleHtml(ServiceMark::html($connection->type, 'sm') . ViewEscape::escape($origin === 'mode' ? 'Turn on ' . $connection->name : $connection->name . ' preview'), id: 'ttag-preview-title') ?>
            <?= ModalChrome::help(HelpDialog::TagSyncPreview, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => $origin === 'mode' ? 'ctx.dismiss' : 'ttag-sync.close-preview']) ?>
        </div>
        <form id="ttag-preview-form" class="modal-form"
              hx-post="/ui/tags/sync/<?= (int) $id ?>/confirm"
              hx-target="<?= ViewEscape::escape($container) ?>"
              hx-swap="innerHTML"
              data-on-mount="ttag-sync.mount-preview" method="post">
            <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
            <input type="hidden" name="from" value="<?= ViewEscape::escape($origin) ?>">
            <input type="hidden" name="fingerprint" value="<?= ViewEscape::escape($plan?->fingerprint() ?? '') ?>">
            <?php if (array_key_exists('filters', $input)): ?>
                <input type="hidden" name="filters_present" value="1">
            <?php endif; ?>
            <?php foreach ($input as $key => $value): ?>
                <?= $hidden($key, $value) ?>
            <?php endforeach; ?>
            <?php foreach ($choices->all() as $choice): ?>
                <?php $formKey = 'choices[' . TagSyncChoices::formKey($choice->remoteKey) . ']'; ?>
                <?= $hidden($formKey . '[key]', $choice->remoteKey) ?>
                <?php if ($choice->label !== null): ?><?= $hidden($formKey . '[label]', $choice->label) ?><?php endif; ?>
                <?php if ($choice->tagId !== null): ?><?= $hidden($formKey . '[link]', (string) $choice->tagId) ?><?php endif; ?>
                <?php if ($choice->import): ?><?= $hidden($formKey . '[import]', '1') ?><?php endif; ?>
            <?php endforeach; ?>
            <div class="modal-body">
                <?php if ($message !== null): ?>
                    <?php if ($refusalReason === TagSyncSettingsRefusal::MissingFilters || $stale): ?>
                        <?= Callout::html(ViewEscape::escape($message), CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['role' => 'alert'], extra: 'ttag-preview-notice') ?>
                    <?php else: ?>
                        <?= Callout::html(ViewEscape::escape($message), CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert'], extra: 'ttag-preview-notice') ?>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($origin === 'mode'): ?>
                    <p class="ttag-dialog-lead">
                        <?php if ($automatic): ?>
                            <span class="option-name">Automatic</span> imports the tags of <?= ViewEscape::escape($connection->name) ?> that its filters and skips do not leave out, now and as new ones appear. Each title here that carries one gets its tag.
                        <?php else: ?>
                            <span class="option-name">Review</span> lists each new tag of <?= ViewEscape::escape($connection->name) ?> under To review, and imports nothing until you choose.
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <?php if ($plan !== null): ?>
                    <div class="settings-stat-tiles ttag-dialog-tiles">
                        <?php foreach ($tiles as $label => $value): ?>
                            <div class="stat-tile">
                                <div class="stat-tile__value"><?= ViewEscape::escape(CountFormatter::format($value)) ?></div>
                                <div class="stat-tile__label"><?= ViewEscape::escape($label) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="ttag-preview-tools">
                        <?= SearchField::open(small: true) ?>
                        <input type="search" class="search-field-input" name="q" value="<?= ViewEscape::escape($search) ?>" data-ttag-preview-search
                               placeholder="Find a tag" aria-label="Find a tag" autocomplete="off"
                               hx-post="<?= ViewEscape::escape($previewUrl) ?>"
                               hx-trigger="input changed delay:300ms, search"
                               hx-target="#ttag-preview-list"
                               hx-select="#ttag-preview-list"
                               hx-swap="outerHTML">
                        <?= SearchField::close() ?>
                    </div>
                    <div id="ttag-preview-list" class="ttag-preview-list">
                        <input type="hidden" name="show" value="<?= ViewEscape::escape($show) ?>">
                        <div class="segmented-control ttag-preview-shows" role="group" aria-label="Rows">
                            <?php foreach (TagSyncDialogPresenter::SHOWS as $value => $label): ?>
                                <?php if ($value !== 'all' && $value !== 'changed' || ($showCounts[$value] ?? 0) > 0): ?>
                                    <button type="button" class="segmented-control__item" aria-pressed="<?= $show === $value ? 'true' : 'false' ?>"
                                            hx-post="<?= ViewEscape::escape($previewUrl) ?>" hx-vals="<?= ViewEscape::jsonAttribute(['show' => $value]) ?>"
                                            hx-target="#ttag-preview-list" hx-select="#ttag-preview-list" hx-swap="outerHTML"><?= ViewEscape::escape($label) ?> <?= ViewEscape::escape(CountFormatter::format($showCounts[$value] ?? 0)) ?></button>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($rows === []): ?>
                            <p class="ttag-sync-hint"><?= ViewEscape::escape(match (true) {
                                $search !== '' => 'No tag of ' . $app . ' matches the search.',
                                ($showCounts['all'] ?? 0) === 0 => 'The sync finds nothing new in ' . $app . '.',
                                default => 'No tag of ' . $app . ' is in this list.',
                            }) ?></p>
                        <?php else: ?>
                            <div class="card card--flush data-table-stack"><table class="data-table data-table--sm data-table--stack">
                                <thead>
                                <tr>
                                    <th class="data-table__fit"><?= ViewEscape::escape($app) ?> Tag</th>
                                    <th class="data-table__num">Titles</th>
                                    <th class="data-table__fit data-table__icon" aria-hidden="true"></th>
                                    <th>Result Here</th>
                                    <th class="data-table__actions" aria-label="Actions"></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($rows as $row): ?>
                                    <?php
                                    /** @var array{key: string, formKey: string, name: string, titles: int, tag: array{label: string, color: ?string, icon: ?string}|null, pills: list<array{text: string, tone: string}>, note: string, noteFilter: array{field: string, operator: string, value: string|int}|null, actions: list<string>, linkTagId: ?int, currentLabel: string, chosenImport: bool} $row */
                                    $choiceName = 'choices[' . $row['formKey'] . ']';
                                    ?>
                                    <tr data-ttag-preview-row>
                                        <td class="data-table__fit data-table__main"><?= TagRemoteName::html($row['name']) ?></td>
                                        <td class="data-table__num data-table__muted" data-label="Titles"><?= ViewEscape::escape(CountFormatter::format($row['titles'])) ?></td>
                                        <td class="data-table__fit data-table__icon data-table__blank ttag-preview-arrow" aria-hidden="true"><span class="ttag-sync-arrow"><?= Icon::ChangedTo->html() ?></span></td>
                                        <td class="data-table__whole" data-label="Result Here">
                                            <div class="ttag-preview-result">
                                                <?php if ($row['tag'] !== null): ?>
                                                    <span data-ttag-preview-chip><?= TitleTagChip::render(['label' => $row['tag']['label'], 'color' => $row['tag']['color'] ?? '', 'icon' => $row['tag']['icon'] ?? '']) ?></span>
                                                <?php endif; ?>
                                                <?php if (in_array('rename', $row['actions'], true)): ?>
                                                    <input type="hidden" name="<?= ViewEscape::escape($choiceName) ?>[key]" value="<?= ViewEscape::escape($row['key']) ?>" disabled data-ttag-preview-rename-key>
                                                    <?php if ($row['chosenImport']): ?>
                                                        <input type="hidden" name="<?= ViewEscape::escape($choiceName) ?>[import]" value="1" disabled data-ttag-preview-rename-key>
                                                    <?php endif; ?>
                                                    <input type="text" data-ttag-preview-rename name="<?= ViewEscape::escape($choiceName) ?>[label]" value="<?= ViewEscape::escape($row['currentLabel']) ?>"
                                                           aria-label="New name for <?= ViewEscape::escape($row['name']) ?>" hidden disabled autocomplete="off"
                                                           hx-post="<?= ViewEscape::escape($previewUrl) ?>" hx-trigger="change" hx-target="<?= ViewEscape::escape($container) ?>" hx-swap="innerHTML">
                                                <?php endif; ?>
                                                <?php foreach ($row['pills'] as $pill): ?>
                                                    <span class="<?= ViewEscape::escape($pillClass($pill['tone'])) ?>"><?= ViewEscape::escape($pill['text']) ?></span>
                                                <?php endforeach; ?>
                                                <?php if ($row['note'] !== ''): ?>
                                                    <span class="ttag-sync-row-note"><?= ViewEscape::escape($row['note']) ?><?php if ($row['noteFilter'] !== null): ?>: <?= TagFilterText::html($row['noteFilter']) ?><?php endif; ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="data-table__actions">
                                            <div class="ttag-preview-actions">
                                                <?php foreach ($row['actions'] as $action): ?>
                                                    <?php if ($action === 'rename'): ?>
                                                        <button type="button" class="btn btn--icon btn--sm btn--ghost" data-action="ttag-sync.rename" data-tooltip="Rename" aria-label="Rename the tag of <?= ViewEscape::escape($row['name']) ?>"><?= Icon::EditItem->html() ?></button>
                                                    <?php elseif ($action === 'link' && $row['linkTagId'] !== null): ?>
                                                        <button type="button" class="btn btn--ghost btn--sm" <?= TagSyncDialogPresenter::postBackAttributes($previewUrl, $container, [$choiceName . '[key]' => $row['key'], $choiceName . '[link]' => (string) $row['linkTagId']]) ?>><?= Icon::LinkAppTag->html() ?> Link Instead</button>
                                                    <?php elseif ($action === 'import'): ?>
                                                        <button type="button" class="btn btn--ghost btn--sm" <?= TagSyncDialogPresenter::postBackAttributes($previewUrl, $container, [$choiceName . '[key]' => $row['key'], $choiceName . '[import]' => '1']) ?>>Import</button>
                                                    <?php elseif ($action === 'undo'): ?>
                                                        <button type="button" class="btn btn--ghost btn--sm" <?= TagSyncDialogPresenter::postBackAttributes($previewUrl, $container, ['clear' => $row['key']]) ?>><?= Icon::Undo->html() ?> Undo</button>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                        <?php endif; ?>
                    </div>
                    <p class="ttag-dialog-note">
                        <?php if ($plan->settings->direction === TagSyncDirection::Both): ?>
                            The sync runs both ways, so each link it creates also adds its tag in <?= ViewEscape::escape($app) ?> to each of its titles that has the tag here from another source.
                        <?php else: ?>
                            Each link the sync creates pulls from <?= ViewEscape::escape($app) ?> and writes nothing to it. An existing <?= OptionName::html('Both Ways') ?> link keeps writing.
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>
            <div class="modal-footer modal-footer--split">
                <?php if ($origin !== 'mode'): ?>
                    <button type="button" class="btn btn--ghost" data-action="ttag-sync.close-preview"><?= Icon::Back->html() ?> Back</button>
                <?php endif; ?>
                <span class="ttag-sync-caption"><?= ViewEscape::escape($caption) ?></span>
                <div class="modal-footer__actions">
                    <?php if ($origin === 'mode'): ?>
                        <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn--primary"<?= $plan === null ? ' disabled' : '' ?>><?= $imports > 0 ? Icon::Import->html() . ' ' : '' ?><?= ViewEscape::escape($confirmLabel) ?></button>
                </div>
            </div>
        </form>
    </div>
</div>
