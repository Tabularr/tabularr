<?php
declare(strict_types=1);

use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\Web\Config\Feature;
use App\Web\Config\FeatureSetting;
use App\Web\Config\Icon;
use App\Web\Controllers\NewSubtitlesSettingsController;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LanguageListField;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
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
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string, string=): (int|string) $bound A key's lower or upper bound.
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

        <?php $speechSetting = $feature(SpeechCheckSetting::KEY); ?>
        <div class="settings-row settings-row--align-start" data-setting-key="speech_sync.new_subtitles">
            <div class="settings-row-key">
                <strong>Check New Subtitles Against the Audio</strong>
                <span class="settings-row-desc"><?= ViewEscape::escape($speechSetting->description) ?></span>
                <?= Callout::html(ViewEscape::escape($speechSetting->warning), CalloutTone::Warning, small: true, extra: 'settings-row-extra', tag: 'p', bodyTag: '') ?>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                    'name' => 'speech_sync.new_subtitles',
                    'options' => $speechSetting->choices,
                    'value' => SpeechCheckSetting::fromSetting($val(SpeechCheckSetting::KEY) ?? $def(SpeechCheckSetting::KEY))->value,
                    'ariaLabel' => 'Check New Subtitles Against the Audio',
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row" data-setting-key="speech_sync.bazarr_check">
            <div class="settings-row-key">
                <strong id="setting-title-speech-sync-bazarr-check">Check Subtitles from Bazarr Against the Audio</strong>
                <span class="settings-row-desc">Checks each subtitle that Bazarr downloads against the audio of its video as soon as it arrives, whatever the setting above says, while <?= OptionName::html('List New Subtitles') ?> is on.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('speech_sync.bazarr_check', $switchOn('speech_sync.bazarr_check')) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="speech_sync.bazarr_write">
            <div class="settings-row-key">
                <strong id="setting-title-speech-sync-bazarr-write">Sync Subtitles from Bazarr to the Audio</strong>
                <span class="settings-row-desc">Syncs a subtitle from Bazarr to the audio when the check lines it up clearly, before anyone looks at it.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('speech_sync.bazarr_write', $switchOn('speech_sync.bazarr_write')) ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('speech_profiles.keep_days') ?> data-setting-key="speech_profiles.keep_days">
            <div class="settings-row-key">
                <strong>Audio Reading Retention</strong>
                <span class="settings-row-desc">The audio reading of a video, which shows when people speak in it, is kept for this many days after a subtitle check last used it, and the waveform that the Edit step of Edit Subtitles draws is kept for this many days after it was last shown, so the next check, sync, or waveform of that video reads nothing from the video file. A shorter time takes less space, but a check of a video whose audio reading was deleted reads the whole video file again, which takes from about half a minute to a few minutes for a two-hour film.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="speech_profiles.keep_days" aria-label="Audio Reading Retention"
                           min="<?= $bound('speech_profiles.keep_days', 'min') ?>" max="<?= $bound('speech_profiles.keep_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('speech_profiles.keep_days') ?? $def('speech_profiles.keep_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('speech_profiles.max_mb') ?> data-setting-key="speech_profiles.max_mb">
            <div class="settings-row-key">
                <strong>Most Space for Audio Readings</strong>
                <span class="settings-row-desc">Past this size, the audio readings and the waveforms used longest ago are deleted first, both counted together. An audio reading takes about 255 KB for each hour of video, and a waveform at most 360 KB for each hour.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="speech_profiles.max_mb" aria-label="Most Space for Audio Readings"
                           min="<?= $bound('speech_profiles.max_mb', 'min') ?>" max="<?= $bound('speech_profiles.max_mb', 'max') ?>"
                           value="<?= ViewEscape::escape($val('speech_profiles.max_mb') ?? $def('speech_profiles.max_mb')) ?>">
                    <?= SettingsUnitChip::html('MB') ?>
                </div>
            </div>
        </div>

    </div>
</section>
