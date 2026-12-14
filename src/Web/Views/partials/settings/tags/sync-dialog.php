<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\Sync\TagRemoteDeleteAction;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncDirection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncSchedule;
use App\Library\TitleTags\Sync\TagSyncScope;
use App\MediaServer\MediaServerService;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\TagSyncDialogPresenter;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagConnectionSummary;

/**
 * The sync settings dialog of one connection, rendered into `#ctx-dialog-anchor`.
 *
 * Every row is in the form, and nothing is saved until Save. A change posts the
 * form to the live route, which answers with the summary under the filters and the name
 * preview. Preview opens the plan of the unsaved settings over the dialog, in
 * `#ttag-sync-preview-layer`, and Save of a connection leaving Off opens it too.
 *
 * @param TagSyncConnection $connection
 * @param TagSyncMode|null $selectedMode the unsaved mode chosen on the app card
 * @param bool $membershipComesFromLibrarySync whether the library sync supplies remote tag membership
 * @param int $reapplyCount tags this sync created that no other app links
 * @param array<string, mixed> $live the summary, the name preview and the matching example
 * @param array{nextDueAt: string, enabled: bool}|null $schedule the own schedule row, when there is one
 * @param list<int> $intervals the own-schedule intervals offered, in minutes
 * @param string $csrfToken
 * @param DateFormatter $dateFormatter template global
 */

/** @var TagSyncConnection $connection */
/** @var array<string, mixed> $live */
/** @var list<int> $intervals */
/** @var string $csrfToken */
/** @var array{nextDueAt: string, enabled: bool}|null $schedule */
$schedule = is_array($schedule ?? null) ? $schedule : null;
/** @var DateFormatter|null $dates */
$dates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$settings = $connection->settings;
$selectedMode = ($selectedMode ?? null) instanceof TagSyncMode ? $selectedMode : $settings->mode;
$reapplyCount = is_int($reapplyCount ?? null) ? $reapplyCount : 0;
// Save waits for a change, unless the app card opened the dialog on a mode not saved yet.
$holdCommit = $selectedMode === $settings->mode;
$id = $connection->connectionId;
$app = ConnectionTypeCatalog::label($connection->type);
// Read here, because the sync-live.php partial included below sets its own $connection.
$keyedByNumber = MediaServerService::tryFrom($connection->type) === null;
$membershipComesFromLibrarySync = (bool) ($membershipComesFromLibrarySync ?? false);

$intervalName = static function (int $minutes): string {
    return match (true) {
        $minutes % 10080 === 0 => CountFormatter::withNoun((int) ($minutes / 10080), 'week', 'weeks'),
        $minutes % 1440 === 0 => CountFormatter::withNoun((int) ($minutes / 1440), 'day', 'days'),
        $minutes % 60 === 0 => CountFormatter::withNoun((int) ($minutes / 60), 'hour', 'hours'),
        default => CountFormatter::withNoun($minutes, 'minute', 'minutes'),
    };
};

$lastRun = $settings->lastRunAt;
$offWithoutLinks = $settings->mode === TagSyncMode::Off && Cast::toInt($linkCount ?? 0) === 0;
$dotState = TagConnectionSummary::stateOf($settings->mode, $settings->lastError, Cast::toInt($linkCount ?? 0));
$filterRows = $settings->filters->filters();
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--lg ttag-sync-dialog" role="dialog" aria-modal="true" aria-labelledby="ttag-sync-title">
        <div class="modal-header">
            <?= ModalChrome::titleHtml(
                ServiceMark::html($connection->type, 'sm') . ViewEscape::name($connection->name) . ' sync settings'
                . StateDot::html(StateDotTone::forTagSync($dotState))
                . '<span class="ttag-sync-when">'
                . match (true) {
                    $offWithoutLinks => 'Sync off',
                    $lastRun === null || $lastRun === '' => 'Not synced',
                    default => ($settings->mode === TagSyncMode::Off ? 'Links synced ' : 'Synced ') . ($dates !== null ? $dates->eventHtml($lastRun) : ViewEscape::escape($lastRun)),
                }
                . '</span>',
                id: 'ttag-sync-title',
            ) ?>
            <?= ModalChrome::help(HelpDialog::TagSync, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <form id="ttag-sync-form" class="modal-form"
              hx-post="/ui/tags/sync/<?= (int) $id ?>"
              hx-target="#ttag-apps"
              hx-swap="outerHTML"
              data-on-mount="ttag-sync.mount-dialog"<?= $holdCommit ? ' data-commit-when-changed' : '' ?> method="post">
            <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
            <input type="hidden" name="filters_present" value="1">
            <div class="modal-body">
                <div class="modal-form-grid modal-form-grid--described modal-form-grid--balanced">
                    <div class="modal-form-section">Sync</div>
                    <div class="modal-form-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Mode</span>
                            <p class="modal-form-desc"><?= OptionLines::html('', [
                                'Off' => 'imports no new tag, and linked tags keep syncing.',
                                'Review' => 'waits for you to accept each new tag.',
                                'Automatic' => 'imports each new tag.',
                            ]) ?></p>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'mode';
                            $segLabel = 'Mode';
                            $segOptions = [TagSyncMode::Off->value => 'Off', TagSyncMode::Review->value => 'Review', TagSyncMode::Automatic->value => 'Automatic'];
                            $segCurrent = $selectedMode->value;
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                        </div>
                    </div>
                    <div class="modal-form-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Direction</span>
                            <p class="modal-form-desc">Both Ways also adds the tag in <?= ViewEscape::escape($app) ?> to each of its titles that has it here from you, a rule, or another connection. It applies to the links the sync creates from now on, and an existing link keeps its own direction.</p>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'direction';
                            $segLabel = 'Direction';
                            $segOptions = [TagSyncDirection::Pull->value => 'Pull from ' . $app, TagSyncDirection::Both->value => 'Both Ways'];
                            $segCurrent = $settings->direction->value;
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                        </div>
                    </div>
                    <div class="modal-form-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Schedule</span>
                            <p class="modal-form-desc">
                                <?php if ($membershipComesFromLibrarySync): ?>
                                    <?= OptionLines::html('', [
                                        'Own Schedule' => 'runs on its interval.',
                                        'With the ' . $app . ' Sync' => 'is fresher, because only that sync reads which titles carry each ' . ConnectionTypeCatalog::tagNoun($connection->type) . '.',
                                    ]) ?>
                                <?php else: ?>
                                    <?= OptionLines::html('', [
                                        'With the ' . $app . ' Sync' => 'runs after a scan that refreshes titles from ' . $app . '.',
                                        'Own Schedule' => 'runs on its interval instead.',
                                    ]) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'schedule';
                            $segLabel = 'Schedule';
                            $segOptions = [TagSyncSchedule::WithApp->value => 'With the ' . $app . ' Sync', TagSyncSchedule::Own->value => 'Own Schedule'];
                            $segCurrent = $settings->schedule->value;
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                            <div class="ttag-sync-inline" data-ttag-sync-when="schedule=own"<?= $settings->schedule === TagSyncSchedule::Own ? '' : ' hidden' ?>>
                                <label for="ttag-sync-interval-input">Every</label>
                                <div id="ttag-sync-interval" data-combo="<?= ViewEscape::jsonAttribute([
                                    'name' => 'interval_minutes',
                                    'options' => array_map(static fn(int $minutes): array => ['value' => (string) $minutes, 'label' => $intervalName($minutes)], $intervals),
                                    'value' => (string) $settings->intervalMinutes,
                                    'className' => 'combobox--sm',
                                ]) ?>"></div>
                                <span class="ttag-sync-hint">
                                    <?php if ($schedule === null): ?>
                                        The first run is one interval after you save.
                                    <?php elseif (!$schedule['enabled']): ?>
                                        Paused on the <?= AppLink::html(SettingsDestination::SystemSchedules) ?> page.
                                    <?php else: ?>
                                        Next run <?= $dates !== null ? $dates->eventHtml($schedule['nextDueAt']) : ViewEscape::escape($schedule['nextDueAt']) ?>, on the <?= AppLink::html(SettingsDestination::SystemSchedules) ?> page.
                                    <?php endif; ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="modal-form-section">Which tags</div>
                    <div class="modal-form-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Tags</span>
                            <p class="modal-form-desc"><?= OptionLines::html('', [
                                'All Except' => 'skips the tags that match a filter.',
                                'Only Matching' => 'takes only the tags that match a filter.',
                            ]) ?></p>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'scope';
                            $segLabel = 'Tags';
                            $segOptions = [TagSyncScope::All->value => 'All', TagSyncScope::Except->value => 'All Except', TagSyncScope::Only->value => 'Only Matching'];
                            $segCurrent = $settings->scope->value;
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                        </div>
                    </div>
                    <div class="modal-form-wide">
                        <div class="ttag-sync-filters" data-ttag-sync-when="scope=except,only"<?= $settings->scope === TagSyncScope::All ? ' hidden' : '' ?>>
                            <div class="ttag-filter-rows" data-ttag-filter-rows data-next-index="<?= count($filterRows) ?>">
                                <?php foreach ($filterRows as $index => $filter): ?>
                                    <?php
                                    $row = $filter->toArray();
                                    [$filterIndex, $filterField, $filterOperator, $filterValue] = [$index, $row['field'], $row['operator'], (string) $row['value']];
                                    require __DIR__ . '/_filter-row.php';
                                    ?>
                                <?php endforeach; ?>
                            </div>
                            <template data-ttag-filter-template>
                                <?php
                                [$filterIndex, $filterField, $filterOperator, $filterValue] = ['__index__', 'name', 'starts_with', ''];
                                require __DIR__ . '/_filter-row.php';
                                ?>
                            </template>
                            <button type="button" class="btn btn--ghost btn--sm" data-action="ttag-editor.add-filter"><?= Icon::AddItem->html() ?> Filter</button>
                        </div>
                        <div id="ttag-sync-summary" class="ttag-sync-summary" aria-live="polite" data-live-morph
                             hx-post="/partials/tags/sync/<?= (int) $id ?>/live"
                             hx-trigger="ttag-sync-input from:#ttag-sync-form delay:350ms"
                             hx-target="this"
                             hx-swap="innerHTML">
                            <?php $part = 'summary';
                            require __DIR__ . '/sync-live.php'; ?>
                        </div>
                    </div>

                    <div class="modal-form-section">New tags<span class="modal-form-section-note">Applied once, when a tag is created. Your later edits are kept until you reapply.</span></div>
                    <div class="modal-form-row modal-form-row--check modal-form-row--switch">
                        <div class="modal-form-key">
                            <span class="modal-form-label" id="ttag-sync-l-separators">Separators</span>
                            <p class="modal-form-desc">Dashes and underscores become spaces.</p>
                        </div>
                        <div class="modal-form-control"><?= TagSyncDialogPresenter::toggleHtml('clean_separators', $settings->cleanSeparators, 'ttag-sync-l-separators') ?></div>
                    </div>
                    <div class="modal-form-row modal-form-row--check modal-form-row--switch">
                        <div class="modal-form-key">
                            <span class="modal-form-label" id="ttag-sync-l-smart-case">Smart Case</span>
                            <p class="modal-form-desc">Names use familiar spellings such as iPhone, YouTube, AMZN, and DVD, with initial capitals for other words. <span class="option-name">Uppercase Abbreviations</span> also keeps unknown words of two or three letters with no vowel, such as PMM, in capitals.</p>
                        </div>
                        <div class="modal-form-control ttag-sync-case">
                            <?= TagSyncDialogPresenter::toggleHtml('smart_case', $settings->smartCase, 'ttag-sync-l-smart-case') ?>
                            <label class="ttag-sync-check<?= $settings->smartCase ? '' : ' is-inactive' ?>">
                                <input type="hidden" name="keep_short_upper" value="0">
                                <input type="checkbox" name="keep_short_upper" value="1"<?= $settings->keepShortUpper ? ' checked' : '' ?>>
                                Uppercase Abbreviations
                            </label>
                        </div>
                    </div>
                    <div class="modal-form-row ttag-sync-tall-row ttag-sync-names-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Name Preview</span>
                            <p class="modal-form-desc">Shows three of this <?= ViewEscape::escape($app) ?>’s tags with the options above.</p>
                        </div>
                        <div class="modal-form-control" id="ttag-sync-names">
                            <?php $part = 'names';
                            require __DIR__ . '/sync-live.php'; ?>
                        </div>
                    </div>
                    <div class="modal-form-row ttag-sync-tall-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">New Tag Color</span>
                            <p class="modal-form-desc"><?= OptionLines::html('', [
                                'Color' => 'uses the color selected below.',
                                'Follow Group' => "uses the group's current color, or the default for ungrouped tags.",
                            ]) ?></p>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'color_source';
                            $segLabel = 'New Tag Color';
                            $segOptions = ['none' => 'None', 'random' => 'Random', 'group' => 'Follow Group', 'custom' => 'Color'];
                            $segCurrent = $settings->color !== null ? 'custom' : ($settings->groupColors ? 'group' : ($settings->randomColors ? 'random' : 'none'));
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                            <div class="ttag-sync-appearance" data-ttag-sync-appearance="color">
                                <input type="hidden" name="color" value="<?= ViewEscape::escape($settings->color ?? '') ?>" data-ttag-editor-color>
                                <?php $color = $settings->color ?? '';
                                require __DIR__ . '/_color-grid.php'; ?>
                            </div>
                        </div>
                    </div>
                    <div class="modal-form-row ttag-sync-tall-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">New Tag Icon</span>
                            <p class="modal-form-desc"><?= OptionLines::html('', [
                                'Icon' => 'uses the icon selected below.',
                                'Follow Group' => "uses the group's current icon, or the default for ungrouped tags.",
                            ]) ?></p>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'icon_source';
                            $segLabel = 'New Tag Icon';
                            $segOptions = ['none' => 'None', 'random' => 'Random', 'group' => 'Follow Group', 'custom' => 'Icon'];
                            $segCurrent = $settings->icon !== null ? 'custom' : ($settings->groupIcons ? 'group' : ($settings->randomIcons ? 'random' : 'none'));
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                            <div class="ttag-sync-appearance" data-ttag-sync-appearance="icon">
                                <input type="hidden" name="icon" value="<?= ViewEscape::escape($settings->icon ?? '') ?>" data-ttag-editor-icon>
                                <div class="icon-picker-quick-grid icon-picker-quick-grid--capped" data-ttag-editor-icon-grid role="group" aria-label="Common tag icons"></div>
                                <div class="icon-picker-actions">
                                    <button type="button" class="btn btn--ghost btn--sm icon-picker-more" data-ttag-editor-icon-more>
                                        <span class="icon-picker-more-preview is-empty" data-icon-picker-preview aria-hidden="true"></span>
                                        <span>More Icons&hellip;</span>
                                    </button>
                                    <button type="button" class="btn btn--ghost btn--sm icon-picker-clear" data-icon-picker-clear hidden>
                                        <span aria-hidden="true">&times;</span> No Icon
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="modal-form-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Media Panel</span>
                            <p class="modal-form-desc">Newly imported tags are shown or hidden in the media panel. Existing tags keep their visibility.</p>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'show_in_media_panel';
                            $segLabel = 'Media Panel';
                            $segOptions = ['1' => 'Shown', '0' => 'Hidden'];
                            $segCurrent = $settings->showInMediaPanel ? '1' : '0';
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                        </div>
                    </div>

                    <div class="modal-form-section">Matching</div>
                    <div class="modal-form-row modal-form-row--check modal-form-row--switch">
                        <div class="modal-form-key">
                            <span class="modal-form-label" id="ttag-sync-l-same-names">Link Same-Named Tags</span>
                            <p class="modal-form-desc">A new tag joins the tag of the same name that another connection links now or linked before. When there is none, it joins a tag here that has that name and no link. Names must match exactly, except for letter case.</p>
                        </div>
                        <div class="modal-form-control">
                            <?= TagSyncDialogPresenter::toggleHtml('link_same_names', $settings->linkSameNames, 'ttag-sync-l-same-names') ?>
                            <div id="ttag-sync-example">
                                <?php $part = 'example';
                                require __DIR__ . '/sync-live.php'; ?>
                            </div>
                        </div>
                    </div>
                    <div class="modal-form-row">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Deleted in <?= ViewEscape::escape($app) ?></span>
                            <?php if ($keyedByNumber): ?>
                                <p class="modal-form-desc">This applies when <?= ViewEscape::escape($app) ?> deleted a tag and made a tag of the same name again under a new number. The link is removed, and titles lose the tag unless you, a rule, or another connection also gives it. A tag another link still holds is kept, and Delete the Tag archives a tag something else still uses. A tag number that <?= ViewEscape::escape($app) ?> no longer has at all stops its link instead, until you link another connection tag or unlink it in the tag editor.</p>
                            <?php else: ?>
                                <p class="modal-form-desc">The link is removed, and titles lose the tag unless you, a rule, or another connection also gives it. A tag another link still holds is kept, and <span class="option-name">Delete the Tag</span> archives a tag something else still uses.</p>
                            <?php endif; ?>
                        </div>
                        <div class="modal-form-control">
                            <?php
                            $segName = 'remote_delete';
                            $segLabel = 'Deleted in ' . $app;
                            $segOptions = [TagRemoteDeleteAction::Archive->value => 'Archive the Tag', TagRemoteDeleteAction::Keep->value => 'Keep the Tag', TagRemoteDeleteAction::Delete->value => 'Delete the Tag'];
                            $segCurrent = $settings->remoteDelete->value;
                            require __DIR__ . '/_sync-segment.php';
                            ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer modal-footer--split">
                <?php if ($settings->mode !== TagSyncMode::Off && $reapplyCount > 0): ?>
                    <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, attributes: ['data-ttag-sync-reapply-warning' => true, 'role' => 'alert', 'hidden' => true], extra: 'ttag-sync-reapply-warning') ?>
                        <span>Reapplying can overwrite the names, colors, and icons of <?= ViewEscape::escape(CountFormatter::withNoun($reapplyCount, 'tag', 'tags')) ?> created by this sync. Shared tags, archived tags, and older imports are excluded. A naming option that is off leaves names in place. None leaves colors and icons in place, and a tag stops following its group unless <?= OptionName::html('Follow Group') ?> is chosen. A name already used by another tag stays unchanged.</span>
                    <?= Callout::close() ?>
                <?php endif; ?>
                <div class="modal-footer__actions">
                    <?= InlineStatus::html('', small: true, attributes: ['id' => 'ttag-sync-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
                    <?php if ($settings->mode !== TagSyncMode::Off && $reapplyCount > 0): ?>
                        <label class="ttag-sync-check ttag-sync-reapply-check"><input type="checkbox" name="reapply_existing" value="1"> Reapply to <?= ViewEscape::escape(CountFormatter::withNoun($reapplyCount, 'existing tag', 'existing tags')) ?></label>
                    <?php endif; ?>
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <button type="button" class="btn btn--ghost" data-ttag-sync-preview
                            hx-post="/ui/tags/sync/<?= (int) $id ?>/preview"
                            hx-vals='{"from":"settings"}'
                            hx-target="#ttag-sync-preview-layer"
                            hx-swap="innerHTML"
                            <?= $selectedMode === TagSyncMode::Off ? 'disabled data-tooltip="Choose Review or Automatic to preview a sync."' : '' ?>><?= Icon::Preview->html() ?> Preview</button>
                    <button type="submit" class="btn btn--primary"<?= $holdCommit ? ' disabled' : '' ?>>Save</button>
                </div>
            </div>
        </form>
    </div>
    <div id="ttag-sync-preview-layer" class="ttag-sync-preview-layer"></div>
</div>
