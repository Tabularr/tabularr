<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * Settings Transfer section of the Backups settings page: the settings bundle that moves
 * preferences to another installation, with its status line under the description. The card
 * holds no field of the page form. All variables and closures below are inherited from the
 * page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="sharing">
    <?= $sectionHead('sharing') ?>
    <div class="card" data-settings-form-exclude>

        <div class="settings-row" data-setting-key="backups.settings_file">
            <div class="settings-row-key">
                <strong>Settings File</strong>
                <span class="settings-row-desc">Exports this installation's settings to a file that another installation imports. A shareable file leaves out every secret, and an encrypted one carries them to a new installation.</span>
                <div class="settings-row-extra">
                    <div id="settings-import-status"></div>
                </div>
            </div>
            <div class="settings-row-value">
                <button class="btn btn--ghost" type="button" id="settings-bundle-import-btn">
                    <i class="<?= Icon::Import->classes() ?>" aria-hidden="true"></i> Import
                </button>
                <button class="btn" type="button" id="settings-bundle-export-btn">
                    <i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export
                </button>
            </div>
        </div>

    </div>
</section>
