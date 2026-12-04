<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * The content of the Restore Watch History dialog, GET /partials/settings/watch-history/{name}/restore.
 *
 * `app/settings-watch-history` starts a dry run as it opens and shows what that found. Restore waits
 * for a dry run of the options as they stand.
 *
 * @var WatchHistorySave $save
 * @var string $service The service's name.
 * @var array<int, string> $titles The save's titles by id.
 * @var string $refusal Why nothing can be restored now, or ''.
 * @var string $otherDatabase Why the save's titles cannot be chosen, because the library database is another one, or ''.
 * @var bool $connected Whether the server can be compared with the save.
 * @var bool $keepsDates Whether the server takes the time an item was played.
 */
$refusal = Cast::toString($refusal ?? '');
$otherDatabase = Cast::toString($otherDatabase ?? '');
$service = Cast::toString($service ?? '');
/** @var array<int, string> $titles */
$titles = $titles ?? [];
$entries = array_map(static fn(int $id, string $name): array => ['value' => (string) $id, 'label' => $name], array_keys($titles), $titles);
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
?>
<div class="modal-header">
    <div class="modal-header__main">
        <?= ModalChrome::title('Restore Watch History', Icon::History, id: 'watch-history-restore-title') ?>
    </div>
    <?= ModalChrome::help(HelpDialog::RestoreWatchHistory, $helpTopics ?? null) ?>
    <?= ModalChrome::close(attributes: ['data-action' => 'watch-history.close']) ?>
</div>
<div class="modal-body" data-watch-restore="<?= ViewEscape::escape($save->name) ?>"<?= $refusal === '' ? ' data-watch-allowed' : '' ?><?= ($connected ?? false) ? ' data-watch-connected' : '' ?> data-on-mount="watch-history.restore-opened">
    <p class="modal-description">Puts back what <?= ViewEscape::escape($save->connectionName) ?> held on <?= ViewEscape::escape($dateFormatter !== null ? $dateFormatter->absolute($save->savedAt) : '') ?>. A file renamed, moved, or replaced since is found by the episode it holds.</p>
    <?php if ($refusal !== ''): ?>
        <div class="field"><?= Callout::html(ViewEscape::escape($refusal), CalloutTone::Warning, Icon::StatusWarning, small: true) ?></div>
    <?php endif; ?>
    <div class="field">
        <label>Accounts</label>
        <div id="watch-history-preview" data-action-change="watch-history.changed">
            <?php include __DIR__ . '/watch-history-preview.php'; ?>
        </div>
    </div>
    <div class="field">
        <label id="watch-history-titles-label">Titles</label>
        <div class="segmented-control" role="radiogroup" aria-labelledby="watch-history-titles-label">
            <input type="radio" class="segmented-control__input" id="watch-history-every-title" name="titles" value="every" data-action-change="watch-history.titles" checked>
            <label class="segmented-control__item" for="watch-history-every-title">Every Title</label>
            <input type="radio" class="segmented-control__input" id="watch-history-chosen-titles" name="titles" value="chosen" data-action-change="watch-history.titles"<?= $entries === [] ? ' disabled' : '' ?>>
            <label class="segmented-control__item" for="watch-history-chosen-titles">Chosen Titles</label>
        </div>
        <div id="watch-history-title-field" data-watch-titles="<?= ViewEscape::jsonAttribute($entries) ?>" hidden></div>
        <?php if ($otherDatabase !== ''): ?>
            <?= Callout::html(ViewEscape::escape($otherDatabase), CalloutTone::Info, Icon::StatusInfo, small: true) ?>
        <?php endif; ?>
    </div>
    <div class="field">
        <label class="field-check"><input type="checkbox" id="watch-history-clear" data-action-change="watch-history.changed"> Clear Marks Not in the Save</label>
        <span class="field-help">Marks an episode unwatched, or lowers its count, position, or rating, where the save says so. When this is off, a restore only adds marks. An episode played since the save is left alone either way.</span>
    </div>
    <div class="field"><?= InlineStatus::html('', attributes: ['data-watch-status' => true, 'role' => 'status']) ?></div>
    <div class="field" id="watch-history-lines"></div>
    <?php if (!($keepsDates ?? false)): ?>
        <?= Callout::html(ViewEscape::escape($service . ' takes no date, so what is put back says it was watched today, and a series not watched to the end comes to the top of Continue Watching.') . ' ' . LearnMore::html(HelpSubject::WatchMarkDatedToday->topic(), $helpTopics ?? null, 'Why does a mark put back show as watched today?'), CalloutTone::Info, Icon::StatusInfo, small: true) ?>
    <?php endif; ?>
</div>
<div class="modal-footer">
    <button class="btn btn--ghost" type="button" data-action="watch-history.close">Cancel</button>
    <button class="btn btn--ghost" type="button" data-action="watch-history.dry-run" data-watch-dry-run disabled>Dry Run</button>
    <button class="btn btn--primary" type="button" data-action="watch-history.restore" data-watch-commit disabled>Restore</button>
</div>
