<?php
declare(strict_types=1);
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * Storage section of the Database settings page: the read-only database directory and,
 * under it in the same flush card, the table of what each database file takes on disk.
 * The table fetches `/partials/settings/database-size` on load and again on the `refresh`
 * event that `app/settings-database` fires after optimize, purge or restore, so the numbers
 * are the ones on disk now rather than the ones at page load. All variables and closures
 * below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $dbDir The database directory as shown for this machine.
 */
?>
<section class="settings-section" id="storage">
    <?= $sectionHead('storage') ?>
    <div class="card card--flush">
        <div class="settings-section-rows">

            <div class="settings-row" data-setting-key="database.directory">
                <div class="settings-row-key">
                    <strong>Database Folder</strong>
                    <span class="settings-row-desc">The database files are stored here. This folder is set in config.json, and a change takes effect after Tabularr restarts.</span>
                </div>
                <div class="settings-row-value">
                    <div class="control-affix control-affix--readonly settings-readonly" data-tooltip="Read only">
                        <input type="text" dir="auto" class="control control--mono settings-input-path" value="<?= ViewEscape::escape($dbDir) ?>"
                               readonly aria-label="Database folder" data-visual-nondeterministic="value">
                        <span class="control-affix__lock" aria-label="Read only"><i class="<?= Icon::Locked->classes() ?>" aria-hidden="true"></i></span>
                    </div>
                </div>
            </div>

        </div>
        <div id="database-size-card" data-live-morph hx-get="/partials/settings/database-size" hx-trigger="load, refresh"
             hx-target="this" hx-swap="innerHTML">
            <p class="data-table-caption">Loading database sizes…</p>
        </div>
    </div>
</section>
