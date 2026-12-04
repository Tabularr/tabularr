<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackTemplateLanguage;

/**
 * The Templates view: the list with its search and its Language, and the chosen template's
 * settings in words. The result panel beside it shows what the template does to a file.
 * app/track-preset-templates fills it. The two hidden fields name the template the form
 * endpoint compiles while this view shows.
 *
 * @var list<array{value: string, label: string, aliases: list<string>}> $languageEntries
 */

$templateLanguageCombo = ViewEscape::jsonAttribute([
    'value' => TrackTemplateLanguage::CODE,
    'options' => array_map(static fn(array $entry): array => ['value' => $entry['value'], 'label' => $entry['label']], $languageEntries ?? []),
    'searchable' => true,
    'searchAbove' => 10,
    'searchPlaceholder' => 'Search languages',
    'ariaLabel' => 'Language',
]);
?>
<div class="shared-builder-templates-list" data-tpb-view="templates">
    <div class="shared-builder-io-region-header">
        <strong><?= Icon::BuilderTemplate->html() ?> Templates</strong>
    </div>
    <div class="shared-builder-templates-controls">
        <?= SearchField::open(small: true, fill: true) ?>
        <input id="tracks-builder-templates-search" type="search" class="search-field-input"
               placeholder="Search templates…" aria-label="Search templates" autocomplete="off"
               data-action-input="track-templates.search">
        <?= SearchField::close() ?>
        <div class="shared-builder-templates-category-control" data-tooltip="Writes templates for this language in place of English.">
            <span id="tracks-builder-templates-language-label">Language</span>
            <div id="tracks-builder-templates-language" class="tpb-template-language" data-combo="<?= $templateLanguageCombo ?>"></div>
        </div>
        <div class="shared-builder-templates-category-control">
            <label for="tracks-builder-templates-categories">Categories</label>
            <?= ToggleSwitch::html(true, [
                'id' => 'tracks-builder-templates-categories',
                'aria-label' => 'Categories',
                'data-action-change' => 'track-templates.categories',
            ], small: true) ?>
        </div>
        <div class="shared-builder-templates-category-control">
            <label for="tracks-builder-templates-selection-mode">Select Multiple</label>
            <?= ToggleSwitch::html(false, [
                'id' => 'tracks-builder-templates-selection-mode',
                'aria-label' => 'Select Multiple',
                'data-action-change' => 'track-templates.selection-mode',
            ], small: true) ?>
        </div>
    </div>
    <div id="tracks-builder-templates-list" class="shared-builder-templates-list-inner"></div>
</div>
<div class="shared-builder-templates-preview" data-tpb-view="templates">
    <div class="shared-builder-io-region-header">
        <div class="shared-builder-templates-details" aria-live="polite">
            <strong><span id="tracks-builder-templates-name">Select a template</span> <span id="tracks-builder-templates-removal"></span></strong>
            <p id="tracks-builder-templates-description"></p>
        </div>
    </div>
    <div class="shared-builder-templates-preview-rows">
        <?php $sections = []; $templatesOob = false; ?>
        <?php require __DIR__ . '/_template-settings.php'; ?>
    </div>
</div>
<input type="hidden" name="_template" id="tracks-builder-template" form="track-preset-form" value="">
<input type="hidden" name="_template_language" id="tracks-builder-template-language" form="track-preset-form" value="">
