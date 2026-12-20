<?php
declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ToggleSwitch;

/**
 * Metadata Providers section of the Metadata settings page: the language and the country that
 * TMDB and TheTVDB answer in, and whether a title uses its original name. All variables and
 * closures below are inherited from the page. How Tabularr matches a title is the Title Matching
 * section below it, in `section-title-matching.php`.
 *
 * Each control is named by its setting and is a field of the page form, so a change waits for
 * the page's Save button.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array{options: list<array{value: string, label: string, group: string}>, value: string} $metadata_language_choice
 * @var array{options: list<array{value: string, label: string, group: string}>, value: string} $metadata_country_choice
 * @var bool $metadata_use_original_title
 */

$emptyChoice = ['options' => [], 'value' => ''];
$language = is_array($metadata_language_choice ?? null) ? $metadata_language_choice : $emptyChoice;
$country = is_array($metadata_country_choice ?? null) ? $metadata_country_choice : $emptyChoice;
?>
<section class="settings-section" id="metadata-providers">
    <?= $sectionHead('metadata-providers') ?>
    <div class="card">
        <div class="settings-row" data-setting-key="metadata.provider_language">
            <div class="settings-row-key">
                <strong>Provider Language</strong>
                <span class="settings-row-desc">
                    Metadata providers answer titles and plots in this language. After the change is saved, the next <?= OptionName::html('Get Recent Changes from Metadata Providers') ?> fetches every title again.
                </span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div id="metadata-provider-language" data-combo="<?= SettingsDropdown::attribute([
                    'name'       => 'metadata.provider_language',
                    'options'    => $language['options'],
                    'value'      => $language['value'],
                    'ariaLabel'  => 'Provider Language',
                    'searchable' => true,
                    'searchPlaceholder' => 'Search languages',
                ]) ?>"></div>
            </div>
        </div>
        <div class="settings-row" data-setting-key="metadata.certification_country">
            <div class="settings-row-key">
                <strong>Certification Country</strong>
                <span class="settings-row-desc">
                    Metadata providers report the certification this country gives a title, such as TV-14 or PG-13. After the change is saved, the next <?= OptionName::html('Get Recent Changes from Metadata Providers') ?> fetches every title again.
                </span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div id="metadata-certification-country" data-combo="<?= SettingsDropdown::attribute([
                    'name'       => 'metadata.certification_country',
                    'options'    => $country['options'],
                    'value'      => $country['value'],
                    'ariaLabel'  => 'Certification Country',
                    'searchable' => true,
                    'searchPlaceholder' => 'Search countries',
                ]) ?>"></div>
            </div>
        </div>
        <div class="settings-row" data-setting-key="metadata.use_original_title">
            <div class="settings-row-key">
                <strong>Use Original Title</strong>
                <span class="settings-row-desc">
                    Titles use the name they were released under in their own country, instead of the name in the chosen language. A library path or a title can choose its own. Saving a change queues Rebuild Title Metadata, which applies it to every title. Rename Files, Rename Title Folders to Match Media Manager, and templates use the new titles from their next run.
                </span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= ToggleSwitch::setting('metadata.use_original_title', (bool) ($metadata_use_original_title ?? false), ['aria-label' => 'Use Original Title']) ?>
            </div>
        </div>
    </div>
</section>
