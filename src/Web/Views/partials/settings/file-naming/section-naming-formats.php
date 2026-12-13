<?php
declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;
use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Naming Formats section of the File Naming settings page: every Sonarr and Radarr naming format,
 * one {@see NamingFormat} a row, then the full preview of the version tag. Each format is a wide
 * block: the format, then an Automatic checkbox, and on the first format of each media manager a
 * Pull button that fills every format of that media manager, and a status line. Automatic copies
 * the format from the connection, and typing into the format turns it off. A format that is empty
 * shows the built-in format a rename uses in its place. The preview reads the Version Tag fields
 * as well as these. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $sonarrConnectionName
 * @var string $radarrConnectionName
 * @var array{previewHtml: string, sampleHtml: string, warningHtml: string, hasServarrConnection: bool} $versionTag
 */
$descriptions = [
    NamingFormat::StandardEpisode->value => 'Names an episode file. The version tag goes where this format holds ' . OptionName::html('Custom Formats') . ', unless ' . OptionName::html('Placement') . ' names another place, and Long Name Handling reads it to find the title in a name.',
    NamingFormat::DailyEpisode->value    => 'Names an episode file of a daily series. Tabularr does not know which series are daily, so Rename from Template names every episode with the Standard Episode Format.',
    NamingFormat::AnimeEpisode->value    => 'Names an episode file of an anime series. Tabularr does not know which series are anime, so Rename from Template names every episode with the Standard Episode Format.',
    NamingFormat::SeriesFolder->value    => 'Names the folder of a series that Sonarr does not manage.',
    NamingFormat::SeasonFolder->value    => 'Names a season folder inside it.',
    NamingFormat::StandardMovie->value   => 'Names a movie file. The version tag goes where this format holds ' . OptionName::html('Custom Formats') . ', unless ' . OptionName::html('Placement') . ' names another place, and Long Name Handling reads it to find the title in a name.',
    NamingFormat::MovieFolder->value     => 'Names the folder of a movie that Radarr does not manage.',
];
$connections = ['sonarr' => $sonarrConnectionName, 'radarr' => $radarrConnectionName];
$managers = ['sonarr' => ['Sonarr', MediaKind::Series], 'radarr' => ['Radarr', MediaKind::Movie]];
?>
<section class="settings-section" id="naming-formats">
    <?= $sectionHead('naming-formats') ?>
    <div class="card">

        <?php foreach ($managers as $type => [$manager, $kind]): ?>
            <?php foreach (NamingFormat::ofKind($kind) as $index => $format): ?>
                <?php
                $source = Cast::toString($val($format->sourceKey()) ?? 'automatic');
                $id = 'naming-format-' . str_replace('_', '-', $format->value);
                $connectionName = $connections[$type];
                $automaticTitle = sprintf(
                    'Copies %s\'s %s setting from %s when a %s connection is saved and each time Prune History and Logs runs.',
                    $manager,
                    $format->label(),
                    $connectionName !== '' ? '"' . $connectionName . '"' : 'the first usable ' . $manager . ' connection',
                    $manager,
                );
                ?>
                <div class="settings-row settings-row--block">
                    <div class="settings-row-key">
                        <strong><?= ViewEscape::escape($format->label()) ?></strong>
                        <span class="settings-row-desc"><?= $descriptions[$format->value] ?></span>
                        <?php if ($format === NamingFormat::StandardEpisode): ?>
                            <details class="settings-row-extra settings-token-ref">
                                <summary>Sonarr Token Reference</summary>
                                <div class="settings-token-ref-grid">
                                    <span><code>{Series TitleYear}</code>: series name and year</span>
                                    <span><code>{season:00}</code> / <code>{episode:00}</code>: padded numbers</span>
                                    <span><code>{[Custom Formats]}</code>: custom format names</span>
                                    <span><code>{[Quality Full]}</code>: quality</span>
                                    <span><code>{-Release Group}</code>: release group</span>
                                    <span><code>{tvdb-{TvdbId}}</code>: the TVDB ID tag Plex reads</span>
                                </div>
                            </details>
                        <?php endif; ?>
                    </div>
                    <div class="settings-row-value settings-row-value--stack">
                        <input type="hidden" name="<?= ViewEscape::escape($format->sourceKey()) ?>" value="<?= ViewEscape::escape($source) ?>">
                        <textarea id="<?= $id ?>" name="<?= ViewEscape::escape($format->key()) ?>"
                                  class="control control--mono settings-input-path<?= $format->namesAFolder() ? '' : ' js-version-tag-field' ?>" rows="<?= $format->namesAFolder() ? 1 : 3 ?>"
                                  data-naming-format="<?= $type ?>" data-naming-format-field="<?= ViewEscape::escape($format->apiField()) ?>"
                                  placeholder="<?= ViewEscape::escape($format->fallback()) ?>"><?= ViewEscape::escape($val($format->key()) ?? $def($format->key())) ?></textarea>
                        <div class="settings-row-actions">
                            <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTitle) ?>">
                                <input type="checkbox" id="<?= $id ?>-automatic"<?= $source !== 'manual' ? ' checked' : '' ?>>
                                <span>Automatic</span>
                            </label>
                            <?php if ($index === 0): ?>
                                <button type="button" class="btn btn--sm" data-layout-pull="<?= $type ?>"<?= $connectionName === '' ? ' disabled' : '' ?>>Pull <?= $manager ?></button>
                                <div id="<?= $type ?>-layout-pull-status" class="filename-layout-pull-status" role="status" aria-live="polite"></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <div class="settings-row settings-row--block" data-setting-key="file_naming.preview">
            <div class="settings-row-key">
                <strong>Preview</strong>
                <span class="settings-row-desc">These four sample names are written as the <?= OptionName::html('Version Tag') ?> section and the Standard formats write them. A name with no quality and no brackets gets a tag only when <?= OptionName::html('Placement') ?> is <?= OptionName::html('Before Release Group') ?> or <?= OptionName::html('End of Filename') ?>.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div id="version-tag-preview-body" class="version-tag-sample"
                     hx-post="/settings/task-config/version-tag-preview"
                     hx-trigger="change delay:200ms from:.js-version-tag-field, input delay:200ms from:.js-version-tag-field"
                     hx-include="#settings-file-naming-form" hx-target="#version-tag-preview-body"
                     hx-swap="innerHTML"><?= Cast::toString($versionTag['previewHtml'] ?? '') ?></div>
            </div>
        </div>

    </div>
</section>
