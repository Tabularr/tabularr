<?php
declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Custom Formats section of the File Naming settings page: how many custom formats to
 * create in Sonarr and Radarr, and the button that creates them. Both rows are advanced,
 * so the section goes with the Show advanced switch. The action row hosts no key, so it
 * is marked by hand. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string ...): string    $adv    Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array{previewHtml: string, sampleHtml: string, warningHtml: string, hasServarrConnection: bool} $versionTag
 */
?>
<section class="settings-section" id="custom-formats"<?= $adv('tasks.version_tag.servarr_format_count') ?>>
    <?= $sectionHead('custom-formats') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('tasks.version_tag.servarr_format_count') ?>>
            <div class="settings-row-key">
                <strong>Custom Formats to Create</strong>
                <span class="settings-row-desc">Tabularr creates one custom format for each version number, so a file whose tag holds a number up to this one keeps its tag through a Sonarr or Radarr rename.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" id="version-tag-format-count" name="tasks.version_tag.servarr_format_count"
                           min="<?= $bound('tasks.version_tag.servarr_format_count', 'min', '1') ?>"
                           max="<?= $bound('tasks.version_tag.servarr_format_count', 'max', '20') ?>"
                           value="<?= ViewEscape::escape($val('tasks.version_tag.servarr_format_count') ?? $def('tasks.version_tag.servarr_format_count')) ?>">
                    <?= SettingsUnitChip::html('formats') ?>
                </div>
            </div>
        </div>

        <div class="settings-row" data-advanced data-setting-key="version_tag.create_formats">
            <div class="settings-row-key">
                <strong>Create the Formats</strong>
                <span class="settings-row-desc"><?= OptionName::html('Create Formats') ?> creates the custom formats in every usable Sonarr and Radarr connection. A format that already exists is set to be included in renames, and nothing else in it changes.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <button type="button" class="btn" hx-post="/settings/task-config/create-version-tag-formats"
                        hx-include="#settings-file-naming-form" hx-target="#version-tag-push-status"<?= $versionTag['hasServarrConnection'] ? '' : ' disabled' ?>>Create Formats</button>
                <div id="version-tag-push-status" class="version-tag-push-status" aria-live="polite"></div>
            </div>
        </div>

    </div>
</section>
