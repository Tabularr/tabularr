<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Library Lists section of the Backups settings page: when a list is written, its folder and
 * how many are kept, then the table of written lists, each with its files to download. The table fetches `/partials/settings/library-lists`
 * on load and again on the `refresh` event `app/settings-database` fires when an export
 * finishes, and holds no field of the page form. All variables and closures below are
 * inherited from the page.
 *
 * @var string $libraryListDir Where library lists are written on this install.
 * @var string $libraryListDirDefault Where a blank Library List Folder resolves to on this install.
 * @var string $libraryListWarning The saved Library List Folder's refusal or same-disk warning, or ''.
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a config key.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
$libraryListDirHint = SettingsDefaultHint::of('library_list_dir', $libraryListDirDefault, environmentDerived: true);
?>
<section class="settings-section" id="library-lists">
    <?= $sectionHead('library-lists') ?>
    <div class="card card--flush">
        <div class="settings-section-rows">
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong id="setting-title-backups-export-library-list">Export Library List with Each Backup</strong>
                    <span class="settings-row-desc">Each backup is followed by a library list of every title and file, on the backup's schedule. A list that fails never fails the backup.</span>
                </div>
                <div class="settings-row-value">
                    <?= $toggle('backups.export_library_list', $isBool($val('backups.export_library_list') ?? $def('backups.export_library_list'))) ?>
                </div>
            </div>

            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Library List Folder</strong>
                    <span class="settings-row-desc">Library lists are written here. Blank uses the library-lists folder under the data root. That folder is usually on the same disk as the database, so a failure of that disk loses both.</span>
                </div>
                <div class="settings-row-value">
                    <div class="dir-status-wrap">
                        <div class="control-join settings-directory-control" data-directory-control>
                            <div class="control-affix"<?= $libraryListDirHint->wrapperAttributesHtml ?>>
                                <input type="text" dir="auto" id="library-list-dir" class="control control--mono settings-input-path" name="library_list_dir"
                                       value="<?= ViewEscape::escape($val('library_list_dir') ?? '') ?>"<?= $libraryListDirHint->inputAttributesHtml ?>
                                       hx-post="/settings/validate-directory" hx-trigger="input changed delay:500ms"
                                       hx-params="library_list_dir" hx-target="#library-list-dir-status">
                                <?= $libraryListDirHint->hintHtml ?>
                            </div>
                            <button type="button" class="btn btn--icon control-join__end settings-directory-picker"
                                    data-directory-picker hidden
                                    aria-label="Choose Library List Folder" data-tooltip="Choose a folder">
                                <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div id="library-list-dir-status" class="dir-status">
                            <?php if ($libraryListWarning !== ''): ?>
                                <span class="dir-status--warn"><i class="<?= Icon::StatusWarning->classes() ?>"></i> <?= OptionName::marked($libraryListWarning) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Library Lists to Keep</strong>
                    <span class="settings-row-desc">Once there are more library lists than this, each new list deletes the oldest one. 0 keeps every list.</span>
                </div>
                <div class="settings-row-value">
                    <div class="control-affix control-affix--with-unit">
                        <input type="number" class="control" name="backups.library_list_retention_count"
                               min="<?= $bound('backups.library_list_retention_count', 'min') ?>"
                               max="<?= $bound('backups.library_list_retention_count', 'max') ?>"
                               value="<?= ViewEscape::escape($val('backups.library_list_retention_count') ?? $def('backups.library_list_retention_count')) ?>">
                        <?= SettingsUnitChip::html('lists') ?>
                    </div>
                </div>
            </div>
        </div>
        <p class="data-table-caption">In <code data-visual-nondeterministic="text"><?= ViewEscape::shownPath($libraryListDir) ?></code>. Each list is a titles CSV, a gzipped files CSV, and the Radarr, Sonarr, and Lidarr list files.</p>
        <div id="library-list-table" data-live-morph data-settings-form-exclude hx-get="/partials/settings/library-lists" hx-trigger="load, refresh"
             hx-target="this" hx-swap="innerHTML">
            <p class="data-table-caption">Loading library lists…</p>
        </div>
    </div>
</section>
