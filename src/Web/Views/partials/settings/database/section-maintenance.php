<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TaskKeyRoles;
use App\Web\Presenters\ViewEscape;

/**
 * Maintenance section of the Database settings page: the actions that reclaim space or remove
 * records nothing on disk answers to. Each is a row with its button in the value column, and
 * they share one status line at the top of the card, which
 * `app/settings-database` writes to and the optimize post swaps. The card holds no field
 * of the page form. All variables and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
/** @var TaskKeyRoles|null $taskKeyRoles The view global holding the task keys by role. */
$taskKeyRoles = $taskKeyRoles ?? null;
?>
<section class="settings-section" id="maintenance">
    <?= $sectionHead('maintenance') ?>
    <div class="card" data-settings-form-exclude>
        <div id="maintenance-actions-status" class="database-action-status card__status" aria-live="polite"></div>

        <div class="settings-row" data-setting-key="database.optimize">
            <div class="settings-row-key">
                <strong>Optimize Databases</strong>
                <span class="settings-row-desc">Checks the databases for damage, then rebuilds each file so reclaimable space returns to the disk. It also runs from its schedule on the <?= AppLink::html(SettingsDestination::SystemSchedules, setting: 'schedules.database_optimize', section: 'system-schedules') ?> page once a week by default, where it rebuilds only a file that has a tenth of its size or more to give back, sooner after an upgrade that leaves much free space, and is never started automatically after adding or removing a library.</span>
            </div>
            <div class="settings-row-value">
                <button id="database-optimize-btn" class="btn database-action-btn" type="button"
                        data-database-action="optimize" data-task-key="<?= ViewEscape::escape($taskKeyRoles instanceof TaskKeyRoles ? $taskKeyRoles->key('databaseOptimize') : '') ?>"
                        data-status-target="maintenance-actions-status"
                        hx-post="/partials/settings/database-optimize"
                        hx-target="#maintenance-actions-status" hx-swap="outerHTML"
                        hx-confirm="This rebuilds every database file so reclaimable space returns to the disk."
                        data-confirm-title="Optimize Databases" data-confirm-variant="warning"
                        data-confirm-ok="Optimize"
                        data-confirm-detail="It clears cached data and task history past its retention. Nothing else can write to a database while it is rebuilt, which takes minutes on a large library."
                        hx-indicator="#maintenance-spinner">
                    <i class="fa-solid fa-compress" aria-hidden="true"></i> Optimize
                </button>
                <span id="maintenance-spinner" class="htmx-indicator" style="display:none"> Working…</span>
            </div>
        </div>

        <div class="settings-row" data-setting-key="database.purge_orphans">
            <div class="settings-row-key">
                <strong>Purge Orphaned Files</strong>
                <span class="settings-row-desc">Removes the records of files whose path belongs to no library. It also removes every title that names no folder, together with all of that title's file records. The files on disk stay, and what it would purge is listed before anything is purged.</span>
            </div>
            <div class="settings-row-value">
                <button id="purge-orphaned-btn" class="btn btn--danger database-action-btn" type="button"
                        data-database-action="purge"
                        data-status-target="maintenance-actions-status">
                    <i class="fa-solid fa-broom" aria-hidden="true"></i> Purge Orphaned Files
                </button>
            </div>
        </div>

        <div class="settings-row" data-setting-key="database.remove_empty_titles">
            <div class="settings-row-key">
                <strong>Remove Empty Titles</strong>
                <span class="settings-row-desc">Removes titles that hold no file, because every file under them moved to another path or a <?= OptionName::html('Library Scan') ?> placed it in another title. A title holding tags or choices you made is kept unless you check it in the list.</span>
            </div>
            <div class="settings-row-value">
                <button id="purge-emptied-titles-btn" class="btn btn--danger database-action-btn" type="button"
                        data-database-action="remove-empty-titles"
                        data-status-target="maintenance-actions-status">
                    <i class="fa-solid fa-folder-minus" aria-hidden="true"></i> Remove Empty Titles
                </button>
            </div>
        </div>

        <div class="settings-row" data-setting-key="database.remove_empty_albums">
            <div class="settings-row-key">
                <strong>Remove Albums Without Audio or Video</strong>
                <span class="settings-row-desc">Removes the albums you choose from those whose files never held a track, such as a folder of covers. Each album is listed with what it holds before anything is removed, and the files stay on disk and in the library.</span>
            </div>
            <div class="settings-row-value">
                <button id="purge-albums-without-media-btn" class="btn btn--danger database-action-btn" type="button"
                        data-database-action="remove-albums"
                        data-status-target="maintenance-actions-status">
                    <?= Icon::AlbumType->html() ?> Remove Albums
                </button>
            </div>
        </div>

    </div>
</section>
