<?php
declare(strict_types=1);

use App\Web\Config\Feature;
use App\Web\Config\FeatureSetting;
use App\Web\Config\Icon;
use App\Web\Controllers\NewSubtitlesSettingsController;
use App\Web\Presenters\LanguageListField;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\ValueCatalogs\CatalogEntry;

/**
 * New Subtitles section of the Scanning settings page: which subtitles wait on the New
 * Subtitles page for a check of their sync with their videos. All variables and closures below
 * are inherited from the page. The settings' names and descriptions come from
 * {@see Feature::NewSubtitles}, which Setup's Features step draws too.
 *
 * Existing Subtitles is no setting. Its library menu is left out of the page form's unsaved
 * state, because its value is not saved, so choosing a library neither lights Save nor holds a
 * person on the page. The menu starts on no choice and offers All Libraries before the
 * libraries, and List Existing Subtitles waits for a choice, then posts it alone and answers
 * with the line under the button, as Measure Now does in the trash's settings.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Whether a stored value reads as on.
 * @var callable(string, bool): string $toggle Renders a settings switch.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<array{id: int, name: string}> $newSubtitleLibraries The libraries List Existing Subtitles offers.
 * @var list<CatalogEntry> $newSubtitleLanguages The languages Languages to List offers.
 */

$newSubtitleLibraries = is_array($newSubtitleLibraries ?? null) ? $newSubtitleLibraries : [];
$newSubtitleLanguages = is_array($newSubtitleLanguages ?? null) ? $newSubtitleLanguages : [];
$libraryOptions = array_map(
    static fn(array $library): array => ['value' => (string) $library['id'], 'label' => $library['name']],
    $newSubtitleLibraries,
);
$libraryCombo = [
    'name'        => 'library_id',
    'options'     => [['value' => NewSubtitlesSettingsController::ALL_LIBRARIES, 'label' => 'All Libraries'], ...$libraryOptions],
    'separators'  => [NewSubtitlesSettingsController::ALL_LIBRARIES],
    'value'       => '',
    'placeholder' => 'Choose a library',
    'ariaLabel'   => 'Library whose subtitles to list',
];
$switchOn = static fn(string $key): bool => $isBool($val($key) ?? $def($key));
// Each setting's description, which Setup's Features step draws from the same place. The names are
// written out, because the settings search reads them from this file, and FeatureSettingsAgreeTest keeps them equal.
$feature = static fn(string $key): FeatureSetting => Feature::NewSubtitles->setting($key) ?? new FeatureSetting($key, $key, '');
?>
<section class="settings-section" id="new-subtitles">
    <?= $sectionHead('new-subtitles') ?>
    <div class="card">

        <div class="settings-row" data-setting-key="new_subtitles.enabled">
            <div class="settings-row-key">
                <strong id="setting-title-new-subtitles-enabled">List New Subtitles</strong>
                <span class="settings-row-desc"><?= ViewEscape::escape($feature('new_subtitles.enabled')->description) ?></span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('new_subtitles.enabled', $switchOn('new_subtitles.enabled')) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="new_subtitles.languages">
            <div class="settings-row-key">
                <strong>Languages to List</strong>
                <span class="settings-row-desc"><?= ViewEscape::escape($feature('new_subtitles.languages')->description) ?></span>
            </div>
            <div class="settings-row-value">
                <?= LanguageListField::html(
                    id: 'new-subtitles-languages',
                    class: 'settings-input-path',
                    name: 'new_subtitles.languages',
                    value: $val('new_subtitles.languages') ?? $def('new_subtitles.languages'),
                    label: 'Languages to list',
                    languages: $newSubtitleLanguages,
                ) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="new_subtitles.list_no_language">
            <div class="settings-row-key">
                <strong id="setting-title-new-subtitles-list-no-language">List Subtitles with No Language</strong>
                <span class="settings-row-desc"><?= ViewEscape::escape($feature('new_subtitles.list_no_language')->description) ?></span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('new_subtitles.list_no_language', $switchOn('new_subtitles.list_no_language')) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="new_subtitles.list_embedded">
            <div class="settings-row-key">
                <strong id="setting-title-new-subtitles-list-embedded">List Embedded Subtitles</strong>
                <span class="settings-row-desc"><?= ViewEscape::escape($feature('new_subtitles.list_embedded')->description) ?></span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('new_subtitles.list_embedded', $switchOn('new_subtitles.list_embedded')) ?>
            </div>
        </div>

        <div class="settings-row" id="new-subtitles-existing" data-setting-key="new_subtitles.list_existing">
            <div class="settings-row-key">
                <strong>Existing Subtitles</strong>
                <span class="settings-row-desc">Lists the subtitles that a library, or every library, already holds, which the <?= OptionName::html('New Subtitles') ?> page otherwise leaves out, because it lists only the subtitles that arrive after <?= OptionName::html('List New Subtitles') ?> was turned on. The settings above choose which of them are listed.</span>
                <div id="new-subtitles-existing-status" class="dir-status" aria-live="polite"></div>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php if ($libraryOptions === []): ?>
                    <p class="field-help">Add a library on the <?= OptionName::html('Libraries') ?> page first, and its subtitles can be listed here.</p>
                <?php else: ?>
                    <div id="new-subtitles-library" data-settings-form-exclude
                         data-combo="<?= ViewEscape::jsonAttribute($libraryCombo) ?>"></div>
                    <button type="button" class="btn" id="new-subtitles-list-existing" disabled hx-post="/ui/settings/scanning/new-subtitles/list-existing"
                            hx-include="#new-subtitles-library" hx-target="#new-subtitles-existing-status" hx-swap="innerHTML" hx-disabled-elt="this">
                        <?= Icon::ListExistingSubtitles->html() ?> List Existing Subtitles
                    </button>
                <?php endif; ?>
            </div>
        </div>

    </div>
</section>
