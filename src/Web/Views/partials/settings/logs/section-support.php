<?php
declare(strict_types=1);

use App\Backup\SupportExport\SupportExportService;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TaskKeyRoles;
use App\Web\Presenters\ViewEscape;

/**
 * Support section of the Logs settings page: the database support export and the smaller
 * recent-log export. Each is a row with its action in the value column and its status line
 * under the description, where a sentence has room. The card holds no field of the page form.
 *
 * @var string $supportExportDir Where a support export is written, or '' when unknown.
 * @var list<array{name: string, button: string, size_bytes: int}> $supportDatabaseFiles The files of the newest support export.
 * @var list<array{name: string, button: string, size_bytes: int}> $supportLogFiles The archive of the newest support log export.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
/** @var TaskKeyRoles|null $taskKeyRoles The view global holding the task keys by role. */
$taskKeyRoles = $taskKeyRoles ?? null;
$supportDatabaseFiles = $supportDatabaseFiles ?? [];
$supportLogFiles = $supportLogFiles ?? [];
?>
<section class="settings-section" id="support">
    <?= $sectionHead('support') ?>
    <div class="card" data-settings-form-exclude>

        <div class="settings-row" data-setting-key="logs.support_export">
            <div class="settings-row-key">
                <strong>Support Export</strong>
                <span class="settings-row-desc"><?= OptionName::html('Create Export') ?> writes a copy of the library database without its credentials. Send this copy, never a backup, when someone asks for your database.</span>
                <div class="settings-row-extra settings-row-extra--groups">
                    <div>
                        <span class="settings-row-desc">Removed: <?= OptionName::marked(SupportExportService::redactionSummary()) ?>. Every stored connection key, notification secret, and API token is also replaced wherever a task log, an event, or a message repeats it.</span>
                        <span class="settings-row-desc">File paths, titles, task history, the account name, and private network addresses stay in it.</span>
                        <?php if ($supportExportDir !== ''): ?>
                            <span class="settings-row-desc">It is written to <code data-visual-nondeterministic="text"><?= ViewEscape::shownPath($supportExportDir) ?></code> as two files: the library, roughly the size of a backup, and a much smaller one ending in <code>_runtime.db.gz</code> holding the task logs and the event history. Send both.</span>
                        <?php endif; ?>
                    </div>
                    <div id="support-export-status" class="database-action-status" aria-live="polite"></div>
                    <?php $supportKind = 'database'; $supportFiles = $supportDatabaseFiles; include __DIR__ . '/support-export-files.php'; ?>
                </div>
            </div>
            <div class="settings-row-value">
                <button id="support-export-btn" class="btn database-action-btn" type="button"
                        data-database-action="support-export" data-task-key="<?= ViewEscape::escape($taskKeyRoles instanceof TaskKeyRoles ? $taskKeyRoles->key('createSupportExport') : '') ?>"
                        data-status-target="support-export-status"
                        hx-post="/partials/settings/support-export"
                        hx-target="#support-export-status" hx-swap="outerHTML"
                        hx-confirm="This copies the whole database with credentials removed."
                        data-confirm-title="Support Export" data-confirm-variant="warning" data-confirm-ok="Create"
                        data-confirm-detail="It can take several minutes and replaces any previous support export."
                        hx-indicator="#support-export-spinner">
                    <i class="fa-solid fa-user-shield" aria-hidden="true"></i> Create Export
                </button>
                <span id="support-export-spinner" class="htmx-indicator" style="display:none"> Working…</span>
            </div>
        </div>

        <div class="settings-row" data-setting-key="logs.support_logs">
            <div class="settings-row-key">
                <strong>Support Logs</strong>
                <span class="settings-row-desc"><?= OptionName::html('Create Log Export') ?> writes a small archive with the latest 20 MB of Tabularr's main log and up to 1 MB of startup errors. It leaves out the database, the archived logs, the logs of Tabularr's other processes, and the log of each task run.</span>
                <div class="settings-row-extra settings-row-extra--groups">
                    <div>
                        <span class="settings-row-desc">Logs can contain file paths and titles. Every stored connection key, notification secret, and API token is replaced wherever a line repeats it, and so are the public addresses of refused calls and failed sign-ins. Review the archive before sharing it.</span>
                        <?php if ($supportExportDir !== ''): ?>
                            <span class="settings-row-desc">It is written to <code data-visual-nondeterministic="text"><?= ViewEscape::shownPath($supportExportDir) ?></code> as one <code>.log.gz</code> file.</span>
                        <?php endif; ?>
                    </div>
                    <div id="support-logs-export-status" class="database-action-status" aria-live="polite"></div>
                    <?php $supportKind = 'logs'; $supportFiles = $supportLogFiles; include __DIR__ . '/support-export-files.php'; ?>
                </div>
            </div>
            <div class="settings-row-value">
                <button id="support-logs-export-btn" class="btn database-action-btn" type="button"
                        data-database-action="support-logs-export" data-task-key="<?= ViewEscape::escape($taskKeyRoles instanceof TaskKeyRoles ? $taskKeyRoles->key('supportLogsExport') : '') ?>"
                        data-status-target="support-logs-export-status"
                        hx-post="/partials/settings/support-logs-export"
                        hx-target="#support-logs-export-status" hx-swap="outerHTML"
                        hx-indicator="#support-logs-export-spinner">
                    <i class="fa-solid fa-file-zipper" aria-hidden="true"></i> Create Log Export
                </button>
                <span id="support-logs-export-spinner" class="htmx-indicator" style="display:none"> Working…</span>
            </div>
        </div>

    </div>
</section>
