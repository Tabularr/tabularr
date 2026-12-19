<?php
declare(strict_types=1);

use App\Backup\BackupEnd;
use App\Backup\BackupStatus;
use App\Backup\Recovery\PreUpdateBackupName;
use App\Backup\SystemBackup;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\GzipFile;
use App\Web\Config\Icon;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\RestoredBackup;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The backup history table, GET /partials/settings/backup-list.
 *
 * It fills the flush card of the Backup History section on Settings → Backups, as the
 * shell's table (docs/SETTINGS_UI.md): one row per past backup, Download and Restore on each
 * one that finished, and a foot line with the count of finished backups and the space all rows take. Created leaves
 * below 1200px and Status below 960px, so the narrow row is the name, the size, Download, and
 * Restore. A row still being written or stopped before it finished has neither button, and the
 * row of a backup that runs shows no size, because its file is not in the folder yet. Download
 * opens the Download Backup dialog, which `app/settings-database` fills in from the row's data.
 *
 * A row's Restore is a button carrying its own post rather than a form, because the
 * table sits inside the page form and a form inside a form is dropped by the parser.
 * `app/settings-database` treats a button that is its own initiator the same way it
 * treats Restore Latest in the section header.
 *
 * Variables injected by the controller:
 *
 * @param list<SystemBackup> $items
 *     List of backup records. An empty array renders the empty message.
 *
 * @param int $limit The most rows the controller lists.
 *
 * @param string $error Non-empty error string to display instead of the
 *                           table, such as "Backup Directory not accessible".
 */

/** @var list<SystemBackup> $items */
$items = $items ?? [];
$error = Cast::toString($error ?? '');
$limit = Cast::toInt($limit ?? 0);

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

// `$byteFormatter` is a ViewRenderer global (see WebRuntimeBootstrapper) and the single
// byte-size authority, so a backup's size reads the same here as everywhere else.
/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
$formatBytes = $byteFormatter !== null
        ? $byteFormatter->format(...)
        : static fn(int $bytes): string => '-';

// The foot counts only finished backups, because a row that stopped or is still being written
// cannot be restored, but the size adds every row's file, since that is what the folder holds.
$totalBytes = 0;
$created = 0;
foreach ($items as $item) {
    $totalBytes += $item->backupSizeBytes;
    if ($item->status === BackupStatus::Created->value) {
        $created++;
    }
}
$count = count($items);

// The newest backup an update made stays outside Retention Count, as BackupService keeps it, and
// its row says so. The rows come newest first.
$keptId = 0;
foreach ($items as $item) {
    if ($item->isRestorable() && PreUpdateBackupName::parse(basename($item->backupPath)) !== null) {
        $keptId = $item->id;
        break;
    }
}
?>
<?php if ($error !== ''): ?>
    <div class="settings-section-rows">
        <?= Callout::html(OptionName::marked($error), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    </div>
<?php elseif ($items === []): ?>
    <p class="data-table-caption">No backup file was found. <?= OptionName::html('Create Backup') ?> writes one to the backup folder.</p>
<?php else: ?>
    <table class="data-table data-table--share data-table--lg data-table--one-line data-table--inset">
        <thead>
        <tr>
            <th>Backup</th>
            <th class="data-table__num">Size</th>
            <th class="data-table__num settings-col-wide">Created</th>
            <th class="data-table__fit settings-col-standard">Status</th>
            <th class="data-table__fit"></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <?php // A backup that runs has no file in the backup folder until its copy is done, so
                  // its row shows no size, and it is marked, so `app/settings-database` knows the
                  // list already shows the backup and refreshes it when the run ends.
            $running = $item->status === BackupStatus::Creating->value && $item->backupSizeBytes === 0;
            // A backup that was stopped or that failed is listed for a day with why, and it has no
            // file, so it shows no size and offers neither Download nor Restore.
            $endReason = BackupEnd::reason($item); ?>
            <tr id="backup-<?= (int) $item->id ?>"<?= $running ? ' data-backup-creating' : '' ?>>
                <?php // The name is the part of its line that shortens, so the gz pill stays in view
                      // beside a long name. The pill says that the size beside it is the compressed
                      // size, without which a backup that reads as a quarter of the database looks
                      // truncated. The tail keeps its spaces, so it is one line here. Why a backup
                      // ended follows under the name and wraps, because a sentence beside it would
                      // push the name out of the cell, and such a row is listed for a day only.?>
                <td class="data-table__fill">
                    <span class="data-table__cut"><span class="data-table__cut-head"<?= ValueTitle::attribute($item->backupName) ?>><?= ViewEscape::name($item->backupName) ?></span><?php if (str_ends_with($item->backupPath, GzipFile::SUFFIX)): ?><span class="data-table__cut-tail"> <?= Badge::html('gz', BadgeTone::Muted, attributes: ['data-tooltip' => 'Compressed with gzip']) ?></span><?php endif; ?></span>
                    <?php if ($endReason !== ''): ?>
                        <span class="data-table__whole data-table__muted" data-backup-end-reason><?= OptionName::marked($endReason) ?></span>
                    <?php endif; ?>
                </td>
                <td class="data-table__num"><?= $running || $endReason !== '' ? '' : ViewEscape::escape($formatBytes($item->backupSizeBytes)) ?></td>
                <td class="data-table__num data-table__muted settings-col-wide"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($item->createdAt) : ViewEscape::escape($item->createdAt) ?></td>
                <?php $status = BackupStatus::tryFrom($item->status); ?>
                <?php // The name cell cuts a long name short, so the mark that says why this
                      // backup stays goes in the status cell, where it is always seen.?>
                <td class="data-table__fit settings-col-standard"><?= $item->id === $keptId
                    ? '<span class="parts parts--inline">' . LineParts::htmlOf([Badge::html('Kept', BadgeTone::Info, attributes: ['data-tooltip' => 'Tabularr keeps this backup outside Retention Count until the next update.']),
                        HelpIcon::popover('Kept Backup', 'This is the newest backup made before an update. Tabularr keeps it outside Retention Count until the next update makes another, because an older version of Tabularr offers to restore it when you go back.')]) . '</span>'
                    : match ($status) {
                    BackupStatus::Creating => Badge::html($status->label(), BadgeTone::Info, attributes: ['data-tooltip' => 'This backup is still being written or checked.', 'data-backup-status' => true]),
                    BackupStatus::Stopped => Badge::html($status->label(), BadgeTone::Warning, attributes: ['data-tooltip' => 'This backup stopped before it finished, so it has no file. Its row goes a day after it stopped.']),
                    BackupStatus::Failed => Badge::html($status->label(), BadgeTone::Danger, attributes: ['data-tooltip' => 'This backup failed, so it has no file. Its row goes a day after it failed.']),
                    BackupStatus::Created => Badge::html($status->label()),
                    null => Badge::html($item->status),
                } ?></td>
                <td class="data-table__actions">
                    <?php if ($item->isRestorable()): ?>
                    <button type="button"
                            class="btn btn--sm btn--ghost"
                            data-backup-download="<?= (int) $item->id ?>"
                            data-backup-name="<?= ViewEscape::escape(basename($item->backupPath)) ?>">Download</button>
                    <button type="button"
                            class="btn btn--sm btn--ghost database-action-btn"
                            data-database-action="restore"
                            data-status-target="backup-actions-status"
                            hx-post="/partials/settings/backup-restore/<?= (int) $item->id ?>"
                            hx-target="#backup-actions-status"
                            hx-swap="outerHTML"
                            hx-confirm="This puts Tabularr back to <?= ViewEscape::escape($item->backupName) ?>. Everything changed since then is lost."
                            data-confirm-title="Restore Backup"
                            data-confirm-variant="danger"
                            data-confirm-ok="Restore"
                            data-confirm-detail="<?= ViewEscape::escape(RestoredBackup::DETAIL) ?>"
                            data-confirm-list-label="What it replaces:"
                            data-confirm-list="<?= ViewEscape::jsonAttribute(ConfirmLines::of(RestoredBackup::cases())) ?>">Restore</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="data-table-foot">
        <span><?= $limit > 0 && $count >= $limit ? 'Newest ' : '' ?><?= ViewEscape::escape(CountFormatter::withNoun($created, 'backup', 'backups')) ?>, <?= ViewEscape::escape($formatBytes($totalBytes)) ?> on disk</span>
    </div>
<?php endif; ?>
