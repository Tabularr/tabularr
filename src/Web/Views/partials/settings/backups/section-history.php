<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\RestoredBackup;
use App\Web\Presenters\TaskKeyRoles;
use App\Web\Presenters\ViewEscape;

/**
 * Backup History section of the Backups settings page: Create Backup, Restore Latest and
 * Export Library List in the section header, the shared status line, the table of past backups with a
 * Restore button per row, and the card of files Tabularr set aside, which shows only while there are any. The header renders on the page and the table fetches
 * `/partials/settings/backup-list` on load and again on the `refresh` event that
 * `app/settings-database` fires when a backup or a restore finishes. The card holds no
 * field of the page form. All variables and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
/** @var TaskKeyRoles|null $taskKeyRoles The view global holding the task keys by role. */
$taskKeyRoles = $taskKeyRoles ?? null;

/** @var string $historyActionsHtml The Create Backup and Restore Latest buttons of the section header, built below. */
ob_start();
?>
<button data-setting-key="backups.create" data-setting-section="history" id="backup-create-btn" class="btn btn--sm btn--primary database-action-btn" type="button"
        data-database-action="backup" data-task-key="<?= ViewEscape::escape($taskKeyRoles instanceof TaskKeyRoles ? $taskKeyRoles->key('backUpDatabase') : '') ?>"
        data-status-target="backup-actions-status"
        hx-post="/partials/settings/backup-create"
        hx-target="#backup-actions-status" hx-swap="outerHTML"
        hx-confirm="This creates a database backup in the configured backup folder."
        data-confirm-title="Create Backup" data-confirm-variant="primary"
        data-confirm-ok="Create Backup"
        hx-indicator="#backup-spinner">
    <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Create Backup
</button>
<button data-setting-key="backups.restore_latest" data-setting-section="history" id="backup-restore-latest-btn" class="btn btn--sm btn--ghost database-action-btn" type="button"
        data-database-action="restore"
        data-status-target="backup-actions-status"
        hx-post="/partials/settings/backup-restore-latest"
        hx-target="#backup-actions-status" hx-swap="outerHTML"
        hx-confirm="This puts Tabularr back to the newest finished backup in the list. Everything changed since then is lost."
        data-confirm-title="Restore Backup" data-confirm-variant="danger"
        data-confirm-ok="Restore"
        data-confirm-detail="<?= ViewEscape::escape(RestoredBackup::DETAIL) ?>"
        data-confirm-list-label="What it replaces:"
        data-confirm-list="<?= ViewEscape::jsonAttribute(ConfirmLines::of(RestoredBackup::cases())) ?>"
        hx-indicator="#backup-spinner">Restore Latest</button>
<button data-setting-key="backups.export_library_list_now" data-setting-section="history" id="library-list-export-btn" class="btn btn--sm btn--ghost database-action-btn" type="button"
        aria-haspopup="dialog" aria-controls="library-list-export-modal">
    <i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export Library List
</button>
<span id="backup-spinner" class="htmx-indicator" style="display:none"> Working…</span>
<?php
$historyActionsHtml = Cast::toString(ob_get_clean());
?>
<section class="settings-section" id="history">
    <?= $sectionHead('history', $historyActionsHtml) ?>
    <div class="card card--flush" data-settings-form-exclude>
        <div id="backup-actions-status" class="database-action-status" aria-live="polite"></div>
        <div id="backup-list-table" data-live-morph hx-get="/partials/settings/backup-list" hx-trigger="load, refresh"
             hx-target="this" hx-swap="innerHTML">
            <p class="data-table-caption">Loading backups…</p>
        </div>
    </div>
    <?php
    // The files Tabularr set aside, in a card of their own that stays hidden while there are none.
    ?>
    <div id="set-aside-files" hidden hx-get="/partials/settings/set-aside-files" hx-trigger="load" hx-target="this" hx-swap="outerHTML"></div>
</section>
