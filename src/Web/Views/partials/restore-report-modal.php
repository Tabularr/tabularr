<?php
declare(strict_types=1);

use App\Backup\RestoreOutcome;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The post-restore confirmation report on Settings → Backups (#restore-report-modal).
 *
 * Drawn into the page's report slot by {@see \App\Web\Services\RestoreReportDialog} when
 * the page is sent, and left out when no restore waits to be reported. The presence of this
 * markup means there is a report, and `settings-database.js` opens it when the page loads, so
 * there is no hidden-by-default state to get wrong.
 *
 * A restore replaces a multi-gigabyte file and reloads the page into a screen that looks
 * like the one before it, which is also what a restore looks like when it landed an
 * almost-empty database or landed nothing at all. "Restore complete." cannot tell those
 * apart, and these numbers can. They are read from the live database at render time, so
 * each one is a fact about the file the user is now on.
 *
 * Variables injected by RestoreReportDialog::html():
 * @param RestoreOutcome $outcome What the restore did.
 * @param list<array{label: string, count: int}> $counts Live row counts, in display order.
 * @param string $databasePath Where the live database is.
 * @param string $databaseSize Its size on disk, already formatted.
 * @param int $schemaVersion Its `PRAGMA user_version`.
 * @param HeldLibrariesPanel|null $heldPanel What the bulk removal guard holds back.
 */

/** @var RestoreOutcome|null $outcome */
$outcome = $outcome ?? null;
if (!$outcome instanceof RestoreOutcome) {
    return;
}

/** @var list<array{label: string, count: int}> $counts */
$counts = is_array($counts ?? null) ? $counts : [];
$databasePath = Cast::toString($databasePath ?? '');
$databaseSize = Cast::toString($databaseSize ?? '');
$schemaVersion = Cast::toInt($schemaVersion ?? 0);
$heldPanel = ($heldPanel ?? null) instanceof HeldLibrariesPanel ? $heldPanel : null;

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

$when = static function (string $utc) use ($dateFormatter): string {
    if ($utc === '') {
        return '<span class="field-help">an unknown time ago</span>';
    }

    return $dateFormatter !== null ? $dateFormatter->eventHtml($utc) : ViewEscape::escape($utc);
};
?>
<div id="restore-report-modal" class="modal-backdrop" data-restore-report-open="1" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="restore-report-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Restore Complete', Icon::StatusSuccess, 'restore-report-title') ?>
            </div>
            <?= ModalChrome::help(HelpDialog::RestoreReport, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-restore-report-close' => true]) ?>
        </div>

        <div class="modal-body modal-body--scrollable">
            <p class="modal-description">
                Restored from <code><?= ViewEscape::name($outcome->backupName) ?></code>, taken
                <?= $when($outcome->backupTakenAt) ?>.
            </p>
            <?php // The numbers first: they are the answer to "did it work?", and everything
                  // below is context for them.?>
            <div class="field">
                <label id="restore-report-contents-label">The database now holds</label>
                <table class="data-table data-table--sm data-table--flush"
                       aria-labelledby="restore-report-contents-label">
                    <tbody>
                    <?php foreach ($counts as $row): ?>
                        <tr>
                            <th scope="row" class="data-table__fill"<?= ValueTitle::attribute($row['label']) ?>><?= ViewEscape::escape($row['label']) ?></th>
                            <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format($row['count'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($counts === []): ?>
                        <tr>
                            <td class="table-empty">The restored database could not be counted.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php include __DIR__ . '/restore-report-held.php'; ?>

            <div class="field">
                <label>Database File</label>
                <div class="restore-report-facts">
                    <div><code><?= ViewEscape::shownPath($databasePath) ?></code></div>
                    <div class="parts"><span><?= ViewEscape::escape($databaseSize) ?></span> <span>schema v<?= $schemaVersion ?></span></div>
                </div>
            </div>

            <?php if ($outcome->safetyBackupName !== ''): ?>
                <?php // The one thing users have asked about unprompted: a backup appears in
                      // the history at restore time and nothing said why. It is the
                      // rollback point, and naming it here says so before it surprises
                      // anyone.?>
                <div class="field">
                    <label>Rollback Point</label>
                    <span class="field-help">
                        The database as it was before this restore was saved first, as
                        <code><?= ViewEscape::name($outcome->safetyBackupName) ?></code>. Restore that
                        backup to undo this. Turn it off with <?= OptionName::html('Backup Before Restore') ?> under
                        <?= OptionName::html('Backup Settings') ?>.
                    </span>
                </div>
            <?php endif; ?>

            <?php if ($outcome->schedulesRealigned !== []): ?>
                <div class="field">
                    <label>Scheduled Tasks</label>
                    <span class="field-help">
                        <?= ViewEscape::escape(CountFormatter::withNoun(count($outcome->schedulesRealigned), 'schedule', 'schedules')) ?>
                        (<?= ViewEscape::escape(implode(', ', $outcome->schedulesRealigned)) ?>)
                        came back from the backup already past due. They were moved to their next
                        run instead of starting now, so the restore does not set off a scan or a
                        backup it does not need.
                    </span>
                </div>
            <?php endif; ?>

            <?php if ($outcome->migrating): ?>
                <div class="field">
                    <label>Schema Upgrade</label>
                    <span class="field-help">
                        This backup was written by an older version, so the restored database is
                        being brought up to the current schema in the background. The counts above
                        are from before that finishes.
                    </span>
                </div>
            <?php endif; ?>

            <?php if ($outcome->configRecoveredPath !== ''): ?>
                <div class="field">
                    <label>Backup's Configuration File</label>
                    <span class="field-help">
                        The backup's libraries, connections, path mappings, and preferences
                        replace the ones in this machine's <code>config.json</code>, which keeps its
                        own folders, tool paths, server, and security settings. The backup's whole
                        file differs, and a copy is saved as
                        <code><?= ViewEscape::shownPath($outcome->configRecoveredPath) ?></code>. It holds
                        every API key, so delete it once you no longer need it.
                    </span>
                </div>
            <?php endif; ?>

            <?php if ($outcome->notes !== []): ?>
                <div class="field">
                    <label>Needs Your Attention</label>
                    <ul class="report-notes">
                        <?php foreach ($outcome->notes as $note): ?>
                            <li><?= ViewEscape::escape($note) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>

        <div class="modal-footer">
            <?php // Dismissing is a POST because it deletes the stored report: reading it must
                  // not, or a reload that raced the dialog would take it away unread.?>
            <button class="btn btn--primary" type="button"
                    data-restore-report-close
                    hx-post="/partials/settings/restore-report/dismiss"
                    hx-target="#restore-report-slot"
                    hx-swap="innerHTML">
                Done
            </button>
        </div>
    </div>
</div>
