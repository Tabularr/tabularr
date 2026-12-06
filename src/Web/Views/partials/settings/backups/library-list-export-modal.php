<?php
declare(strict_types=1);

use App\Backup\LibraryList\LibraryListExporter;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TaskKeyRoles;
use App\Web\Presenters\ViewEscape;

/**
 * The Export Library List dialog on Settings → Backups (#library-list-export-modal).
 *
 * It asks for the day and which files to list, and its form launches Export Library List. The run reports on the Backup History status line, and the Library Lists table
 * refreshes when it ends, through `app/settings-database`. The day picker starts at the first
 * scan, because the history knows nothing removed before it.
 *
 * @var string $csrfToken Raw CSRF token, inherited from the including page.
 * @var string $libraryListDir Where the lists are written.
 * @var string $libraryListToday Today as `Y-m-d` in the configured time zone.
 * @var string $libraryListEarliest The first scan's day as `Y-m-d`, or '' for an empty library.
 */
$csrfEsc = ViewEscape::escape(Cast::toString($csrfToken ?? ''));
$today = Cast::toString($libraryListToday ?? '');
$earliest = Cast::toString($libraryListEarliest ?? '');
/** @var TaskKeyRoles|null $taskKeyRoles The view global holding the task keys by role. */
$taskKeyRoles = $taskKeyRoles ?? null;
?>
<div id="library-list-export-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="library-list-export-title">
        <form id="library-list-export-form"
              hx-post="/partials/settings/library-list-export"
              hx-target="#backup-actions-status" hx-swap="outerHTML" method="post">
            <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
            <div class="modal-header">
                <div class="modal-header__main">
                    <?= ModalChrome::title('Export Library List', Icon::Export, id: 'library-list-export-title') ?>
                </div>
                <?= ModalChrome::help(HelpDialog::ExportLibraryList, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-library-list-close' => true]) ?>
            </div>
            <div class="modal-body">
                <p class="modal-description">Writes every title and file of your libraries with each title's TMDB, TVDB, IMDb, and MusicBrainz IDs, so you can add them to Radarr, Sonarr, and Lidarr again after losing the files.</p>
                <div class="field">
                    <label for="library-list-export-date">Date</label>
                    <input type="date" id="library-list-export-date" name="date" class="control"
                           value="<?= ViewEscape::escape($today) ?>" max="<?= ViewEscape::escape($today) ?>"
                           <?= $earliest !== '' ? 'min="' . ViewEscape::escape($earliest) . '"' : '' ?> required>
                    <span class="field-help">
                        <?php if ($earliest !== ''): ?>
                            The earliest date is <?= ViewEscape::escape($earliest) ?>, when this database first scanned the library. It knows nothing removed before then.
                        <?php else: ?>
                            No library has been scanned yet, so there is nothing to list.
                        <?php endif; ?>
                    </span>
                </div>
                <div class="field">
                    <label id="library-list-export-files-label">Files</label>
                    <span class="field-help"><?= OptionName::html('Every File') ?> lists the library as it was on the date and marks each title and file removed since. <?= OptionName::html('Removed Files Only') ?> lists what it has lost since.</span>
                    <div class="segmented-control" role="radiogroup" aria-labelledby="library-list-export-files-label">
                        <input type="radio" class="segmented-control__input" id="library-list-export-every" name="files" value="every" checked>
                        <label class="segmented-control__item" for="library-list-export-every">Every File</label>
                        <input type="radio" class="segmented-control__input" id="library-list-export-removed" name="files" value="removed">
                        <label class="segmented-control__item" for="library-list-export-removed">Removed Files Only</label>
                    </div>
                </div>
                <div class="field">
                    <label>Writes</label>
                    <span class="field-help">
                        <code data-library-list-name="titles"><?= ViewEscape::escape(LibraryListExporter::titlesFileName($today)) ?></code>,
                        <code data-library-list-name="files"><?= ViewEscape::escape(LibraryListExporter::filesFileName($today)) ?></code>,
                        <code><?= ViewEscape::escape(LibraryListExporter::RADARR_LIST) ?></code>,
                        <code><?= ViewEscape::escape(LibraryListExporter::SONARR_LIST) ?></code>, and
                        <code><?= ViewEscape::escape(LibraryListExporter::LIDARR_LIST) ?></code>.
                        A library of 138,000 files makes about 7 MB.
                    </span>
                </div>
                <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::BackupsLibraryListFiles)): ?>
                <?= Callout::html(
                    'The files go to ' . ViewEscape::escape(Cast::toString($libraryListDir ?? '')) . '. The run shows in the task monitor, and the files appear under Library Lists when it ends.',
                    CalloutTone::Info,
                    Icon::StatusInfo,
                    small: true,
                    tip: HelpTip::BackupsLibraryListFiles,
                ) ?>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button class="btn btn--ghost" type="button" data-library-list-close>Cancel</button>
                <button class="btn btn--primary database-action-btn" type="submit"
                        data-database-action="library-list"
                        data-task-key="<?= ViewEscape::escape($taskKeyRoles instanceof TaskKeyRoles ? $taskKeyRoles->key('libraryListExport') : '') ?>"
                        data-status-target="backup-actions-status"<?= $earliest === '' ? ' disabled' : '' ?>>
                    <i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export
                </button>
            </div>
        </form>
    </div>
</div>
