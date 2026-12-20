<?php
declare(strict_types=1);

use App\MediaInfo\DetailedMediaInfoMode;
use App\Web\Config\Icon;
use App\Web\Presenters\ExtensionListField;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * MediaInfo and Matching section of the Scanning settings page: which indexed files are
 * probed for mediainfo and matched against Sonarr, Radarr and Plex. A file left out
 * stays indexed and visible. Its last row is Detailed MediaInfo, which chooses when a file's
 * detailed read happens. All variables and closures below are inherited from the page.
 *
 * The Only field carries no placeholder naming its registered default, because repeating
 * it as the empty-state hint says the opposite of the truth: an empty Only list enriches
 * every file type rather than falling back to the default groups.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="enrichment">
    <?= $sectionHead('enrichment') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Only These Extensions</strong>
                <span class="settings-row-desc">Only an indexed file with one of these extensions is read by MediaInfo and matched to your media managers and media servers. Blank reads and matches every indexed file.</span>
                <div class="settings-row-extra settings-suggestion">
                    <p class="settings-suggestion-text">
                        The default list holds audio, video, and disc image files, and <?= OptionName::html('Use Default') ?> puts it back. Other indexed files stay in the library without their MediaInfo.
                    </p>
                    <button type="button" class="btn btn--sm settings-suggestion-btn"
                            data-apply-suggestions
                            data-suggestion-applied-message="MediaInfo and Matching now uses audio, video, and disc image files."
                            data-suggestion-current-message="MediaInfo and Matching already uses audio, video, and disc image files.">
                        <i class="<?= Icon::AutomaticRule->classes() ?>" aria-hidden="true"></i> Use Default
                    </button>
                </div>
            </div>
            <div class="settings-row-value">
                <?= ExtensionListField::html(
                    id: 'enrich-only-extensions',
                    class: 'settings-input-path',
                    name: 'library.enrich.only_extensions',
                    value: $val('library.enrich.only_extensions') ?? $def('library.enrich.only_extensions'),
                    label: 'Extensions read by MediaInfo and matched',
                    suggested: $def('library.enrich.only_extensions'),
                ) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Exclude Extensions</strong>
                <span class="settings-row-desc">A file with one of these extensions stays indexed and is not read by MediaInfo or matched.</span>
            </div>
            <div class="settings-row-value">
                <?= ExtensionListField::html(
                    id: 'exclude-no-enrich-extensions',
                    class: 'settings-input-path',
                    name: 'library.exclude.no_enrich_extensions',
                    value: $val('library.exclude.no_enrich_extensions') ?? $def('library.exclude.no_enrich_extensions'),
                    label: 'Extensions not read by MediaInfo or matched',
                ) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Exclude Path Patterns</strong>
                <span class="settings-row-desc">A file whose path matches one of these patterns stays indexed and is not read by MediaInfo or matched. Write one pattern per line.</span>
            </div>
            <div class="settings-row-value">
                <textarea id="exclude-no-enrich-patterns" name="library.exclude.no_enrich_patterns"
                          class="control control--mono settings-input-path" rows="3"><?= ViewEscape::escape($val('library.exclude.no_enrich_patterns') ?? $def('library.exclude.no_enrich_patterns')) ?></textarea>
            </div>
        </div>

        <div class="settings-row settings-row--align-start">
            <div class="settings-row-key">
                <strong id="setting-title-scan-detailed-mediainfo">Detailed MediaInfo</strong>
                <span class="settings-row-desc">The option chosen here decides when Tabularr reads the Detailed MediaInfo of each file. A fast read takes only the start of a file, so a scan shows your files several times sooner, and for some video files it leaves a few audio and video details empty or wrong until the detailed read. A task that needs one of those details for a file leaves that file out until its Detailed MediaInfo is read.</span>
                <details class="reference-disclosure settings-row-extra" data-fast-read-differences>
                    <summary>What a Fast Read Can Get Wrong</summary>
                    <?php include __DIR__ . '/../../mediainfo-fast-differences.php'; ?>
                </details>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        'name' => 'scan.detailed_mediainfo',
                        'options' => array_map(static fn(DetailedMediaInfoMode $mode): array => [
                                'value' => $mode->value,
                                'label' => $mode->label(),
                                'description' => $mode->description(),
                        ], DetailedMediaInfoMode::cases()),
                        'value' => DetailedMediaInfoMode::fromStored($val('scan.detailed_mediainfo') ?? $def('scan.detailed_mediainfo'))->value,
                        'ariaLabel' => 'Detailed MediaInfo',
                ]) ?>"></div>
            </div>
        </div>

    </div>
</section>
