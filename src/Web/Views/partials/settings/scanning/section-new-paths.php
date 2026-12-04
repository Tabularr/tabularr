<?php
declare(strict_types=1);

/**
 * The New Library Paths section of the Scanning settings page: Read NFO Files for every library
 * path added from now on, which says what a scan of such a path reads. It is the same choice that
 * Setup's Connections step offers, by the same name and description. The name is written out,
 * because the settings search reads it from this file, and a test holds it to
 * {@see NewPathNfoChoice::LABEL}. The switch is a field of the page form, so a change waits for
 * the page's Save button. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Whether a stored value reads as on.
 * @var callable(string, bool): string $toggle Renders a settings switch.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */

use App\Web\Presenters\NewPathNfoChoice;

?>
<section class="settings-section" id="new-paths">
    <?= $sectionHead('new-paths') ?>
    <div class="card">
        <div class="settings-row" data-setting-key="library.new_paths_read_nfo">
            <div class="settings-row-key">
                <strong id="setting-title-library-new-paths-read-nfo">Read NFO Files</strong>
                <span class="settings-row-desc"><?= NewPathNfoChoice::descriptionHtml() ?></span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('library.new_paths_read_nfo', $isBool($val('library.new_paths_read_nfo') ?? $def('library.new_paths_read_nfo'))) ?>
            </div>
        </div>
    </div>
</section>
