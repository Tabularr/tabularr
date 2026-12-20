<?php
declare(strict_types=1);

use App\MediaTable\OnlinePresets\OnlinePresets;
use App\Web\Config\Feature;
use App\Web\Config\PresetMenuDescriptions;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * Presets section of the Media Table settings page: whether the preset builders offer the presets
 * of the preset website, and whether a menu of presets shows each preset's description. All
 * variables and closures below are inherited from the page. The description of Online Presets
 * comes from {@see Feature::OnlinePresets}, which Setup's Features step draws too, and its name
 * stays written out here, because the settings search reads it from this file.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(mixed): bool           $isBool Truthy-string test.
 * @var callable(string, bool): string  $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="presets">
    <?= $sectionHead('presets') ?>
    <div class="card">

        <div class="settings-row" data-setting-key="ui.online_presets">
            <div class="settings-row-key">
                <strong id="setting-title-ui-online-presets">Online Presets</strong>
                <span class="settings-row-desc"><?= ViewEscape::escape(Feature::OnlinePresets->setting(OnlinePresets::SETTING)->description ?? '') ?></span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.online_presets', $isBool($val('ui.online_presets') ?? $def('ui.online_presets'))) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="ui.preset_menu_descriptions">
            <div class="settings-row-key">
                <strong id="setting-title-ui-preset-menu-descriptions">Preset Descriptions in Menus</strong>
                <span class="settings-row-desc">A menu of presets shows each preset's description under its name under Show, and hides it under Hide. Automatic hides the descriptions in the Styles, Columns, and Filters menus of the Media Table page and in the Preset menus of the column, filter, and style builders, whose presets explain themselves, and shows them in every other menu of presets, such as the menus of task presets. A hidden description appears when you hover over the preset.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                    'name'    => 'ui.preset_menu_descriptions',
                    'options' => PresetMenuDescriptions::options(),
                    'value'   => PresetMenuDescriptions::fromSetting($val('ui.preset_menu_descriptions') ?? $def('ui.preset_menu_descriptions'))->value,
                ]) ?>"></div>
            </div>
        </div>

    </div>
</section>
