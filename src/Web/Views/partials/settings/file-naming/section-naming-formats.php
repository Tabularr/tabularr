<?php
declare(strict_types=1);

use App\Config\Model\NamingFormat;
use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Naming Formats section of the File Naming settings page: every Sonarr and Radarr naming format,
 * one {@see NamingFormat} a row, then the full preview of the version tag. The section's header
 * holds Copy Formats from Sonarr and Copy Formats from Radarr, each of which fills every format of
 * its media manager and is off while there is no such connection, and their status lines open the
 * card. Each format is a wide block: the format, then an Automatic checkbox. Automatic copies
 * the format from the connection, and typing into the format turns it off. A format that is empty
 * shows the built-in format a rename uses in its place. Each row names its settings literally, so
 * the settings search finds it. The preview reads the Version Tag fields as well as these. All
 * variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $sonarrConnectionName
 * @var string $radarrConnectionName
 * @var array{previewHtml: string, sampleHtml: string, warningHtml: string, hasServarrConnection: bool} $versionTag
 */
$source = static fn(NamingFormat $format): string => Cast::toString($val($format->sourceKey()) ?? 'automatic');
$text = static fn(NamingFormat $format): string => Cast::toString($val($format->key()) ?? $def($format->key()));
// The checkbox's tooltip says what Automatic copies and when, which the row leaves out.
$automaticTip = static fn(NamingFormat $format, string $manager, string $connectionName): string => sprintf(
    'Copies %s\'s %s setting from %s when a %s connection is saved and each time Prune History and Logs runs.',
    $manager,
    $format->label(),
    $connectionName !== '' ? '"' . $connectionName . '"' : 'the first usable ' . $manager . ' connection',
    $manager,
);
$checked = static fn(NamingFormat $format): string => $source($format) !== 'manual' ? ' checked' : '';
// The buttons fill every format of one media manager, so they stand in the section's header
// rather than on one format's row.
$copyButtonsHtml = '<button type="button" class="btn btn--sm" data-layout-pull="sonarr" data-setting-key="naming_formats.copy_from_sonarr" data-setting-section="naming-formats"' . ($sonarrConnectionName === '' ? ' disabled' : '') . '>Copy Formats from Sonarr</button>'
    . '<button type="button" class="btn btn--sm" data-layout-pull="radarr" data-setting-key="naming_formats.copy_from_radarr" data-setting-section="naming-formats"' . ($radarrConnectionName === '' ? ' disabled' : '') . '>Copy Formats from Radarr</button>';
?>
<section class="settings-section" id="naming-formats">
    <?= $sectionHead('naming-formats', $copyButtonsHtml) ?>
    <div class="card">

        <div class="filename-layout-pull-statuses">
            <div id="sonarr-layout-pull-status" class="filename-layout-pull-status" role="status" aria-live="polite"></div>
            <div id="radarr-layout-pull-status" class="filename-layout-pull-status" role="status" aria-live="polite"></div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="library.sonarr_episode_filename_layout library.sonarr_layout_source">
            <div class="settings-row-key">
                <strong>Standard Episode Format</strong>
                <span class="settings-row-desc">Names an episode file, unless the series type in Sonarr gives it one of the next two formats. The version tag goes where the file's format holds <?= OptionName::html('Custom Formats') ?>, unless <?= OptionName::html('Placement') ?> names another place, and <?= OptionName::html('Long Name Handling') ?> reads it to find the title in a name.</span>
                <details class="settings-row-extra settings-token-ref">
                    <summary>Sonarr Token Reference</summary>
                    <div class="settings-token-ref-grid">
                        <span><code>{Series TitleYear}</code>: series name and year</span>
                        <span><code>{season:00}</code> / <code>{episode:00}</code>: padded numbers</span>
                        <span><code>{[Custom Formats]}</code>: custom format names</span>
                        <span><code>{[Quality Full]}</code>: quality</span>
                        <span><code>{-Release Group}</code>: release group</span>
                        <span><code>{tvdb-{TvdbId}}</code>: the ID tag Plex reads</span>
                    </div>
                </details>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.sonarr_layout_source" value="<?= ViewEscape::escape($source(NamingFormat::StandardEpisode)) ?>">
                <textarea id="naming-format-standardepisode" name="library.sonarr_episode_filename_layout" class="control control--mono settings-input-path js-version-tag-field" rows="3"
                          data-naming-format="sonarr" data-naming-format-field="standardEpisodeFormat"
                          placeholder="<?= ViewEscape::escape(NamingFormat::StandardEpisode->fallback()) ?>"><?= ViewEscape::escape($text(NamingFormat::StandardEpisode)) ?></textarea>
                <div class="settings-row-actions">
                    <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTip(NamingFormat::StandardEpisode, 'Sonarr', $sonarrConnectionName)) ?>">
                        <input type="checkbox" id="naming-format-standardepisode-automatic"<?= $checked(NamingFormat::StandardEpisode) ?>>
                        <span>Automatic</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="library.sonarr_daily_episode_format library.sonarr_daily_episode_format_source">
            <div class="settings-row-key">
                <strong>Daily Episode Format</strong>
                <span class="settings-row-desc">Names an episode file of a series whose type in Sonarr is Daily. A special takes the <?= OptionName::html('Standard Episode Format') ?>.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.sonarr_daily_episode_format_source" value="<?= ViewEscape::escape($source(NamingFormat::DailyEpisode)) ?>">
                <textarea id="naming-format-dailyepisode" name="library.sonarr_daily_episode_format" class="control control--mono settings-input-path" rows="3"
                          data-naming-format="sonarr" data-naming-format-field="dailyEpisodeFormat"
                          placeholder="<?= ViewEscape::escape(NamingFormat::DailyEpisode->fallback()) ?>"><?= ViewEscape::escape($text(NamingFormat::DailyEpisode)) ?></textarea>
                <div class="settings-row-actions">
                    <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTip(NamingFormat::DailyEpisode, 'Sonarr', $sonarrConnectionName)) ?>">
                        <input type="checkbox" id="naming-format-dailyepisode-automatic"<?= $checked(NamingFormat::DailyEpisode) ?>>
                        <span>Automatic</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="library.sonarr_anime_episode_format library.sonarr_anime_episode_format_source">
            <div class="settings-row-key">
                <strong>Anime Episode Format</strong>
                <span class="settings-row-desc">Names an episode file of a series whose type in Sonarr is Anime. An episode with no absolute number, such as a special, takes the <?= OptionName::html('Standard Episode Format') ?>.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.sonarr_anime_episode_format_source" value="<?= ViewEscape::escape($source(NamingFormat::AnimeEpisode)) ?>">
                <textarea id="naming-format-animeepisode" name="library.sonarr_anime_episode_format" class="control control--mono settings-input-path" rows="3"
                          data-naming-format="sonarr" data-naming-format-field="animeEpisodeFormat"
                          placeholder="<?= ViewEscape::escape(NamingFormat::AnimeEpisode->fallback()) ?>"><?= ViewEscape::escape($text(NamingFormat::AnimeEpisode)) ?></textarea>
                <div class="settings-row-actions">
                    <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTip(NamingFormat::AnimeEpisode, 'Sonarr', $sonarrConnectionName)) ?>">
                        <input type="checkbox" id="naming-format-animeepisode-automatic"<?= $checked(NamingFormat::AnimeEpisode) ?>>
                        <span>Automatic</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="library.sonarr_series_folder_format library.sonarr_series_folder_format_source">
            <div class="settings-row-key">
                <strong>Series Folder Format</strong>
                <span class="settings-row-desc">Names the folder of a series that Sonarr does not manage.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.sonarr_series_folder_format_source" value="<?= ViewEscape::escape($source(NamingFormat::SeriesFolder)) ?>">
                <input type="text" id="naming-format-seriesfolder" name="library.sonarr_series_folder_format" class="control control--mono settings-input-path"
                          data-naming-format="sonarr" data-naming-format-field="seriesFolderFormat"
                          placeholder="<?= ViewEscape::escape(NamingFormat::SeriesFolder->fallback()) ?>" value="<?= ViewEscape::escape($text(NamingFormat::SeriesFolder)) ?>">
                <div class="settings-row-actions">
                    <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTip(NamingFormat::SeriesFolder, 'Sonarr', $sonarrConnectionName)) ?>">
                        <input type="checkbox" id="naming-format-seriesfolder-automatic"<?= $checked(NamingFormat::SeriesFolder) ?>>
                        <span>Automatic</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="library.sonarr_season_folder_format library.sonarr_season_folder_format_source">
            <div class="settings-row-key">
                <strong>Season Folder Format</strong>
                <span class="settings-row-desc">Names a numbered season folder inside a series folder.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.sonarr_season_folder_format_source" value="<?= ViewEscape::escape($source(NamingFormat::SeasonFolder)) ?>">
                <input type="text" id="naming-format-seasonfolder" name="library.sonarr_season_folder_format" class="control control--mono settings-input-path"
                          data-naming-format="sonarr" data-naming-format-field="seasonFolderFormat"
                          placeholder="<?= ViewEscape::escape(NamingFormat::SeasonFolder->fallback()) ?>" value="<?= ViewEscape::escape($text(NamingFormat::SeasonFolder)) ?>">
                <div class="settings-row-actions">
                    <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTip(NamingFormat::SeasonFolder, 'Sonarr', $sonarrConnectionName)) ?>">
                        <input type="checkbox" id="naming-format-seasonfolder-automatic"<?= $checked(NamingFormat::SeasonFolder) ?>>
                        <span>Automatic</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="library.radarr_movie_filename_layout library.radarr_layout_source">
            <div class="settings-row-key">
                <strong>Standard Movie Format</strong>
                <span class="settings-row-desc">Names a movie file. The version tag goes where this format holds <?= OptionName::html('Custom Formats') ?>, unless <?= OptionName::html('Placement') ?> names another place, and <?= OptionName::html('Long Name Handling') ?> reads it to find the title in a name.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.radarr_layout_source" value="<?= ViewEscape::escape($source(NamingFormat::StandardMovie)) ?>">
                <textarea id="naming-format-standardmovie" name="library.radarr_movie_filename_layout" class="control control--mono settings-input-path js-version-tag-field" rows="3"
                          data-naming-format="radarr" data-naming-format-field="standardMovieFormat"
                          placeholder="<?= ViewEscape::escape(NamingFormat::StandardMovie->fallback()) ?>"><?= ViewEscape::escape($text(NamingFormat::StandardMovie)) ?></textarea>
                <div class="settings-row-actions">
                    <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTip(NamingFormat::StandardMovie, 'Radarr', $radarrConnectionName)) ?>">
                        <input type="checkbox" id="naming-format-standardmovie-automatic"<?= $checked(NamingFormat::StandardMovie) ?>>
                        <span>Automatic</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="library.radarr_movie_folder_format library.radarr_movie_folder_format_source">
            <div class="settings-row-key">
                <strong>Movie Folder Format</strong>
                <span class="settings-row-desc">Names the folder of a movie that Radarr does not manage.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.radarr_movie_folder_format_source" value="<?= ViewEscape::escape($source(NamingFormat::MovieFolder)) ?>">
                <input type="text" id="naming-format-moviefolder" name="library.radarr_movie_folder_format" class="control control--mono settings-input-path"
                          data-naming-format="radarr" data-naming-format-field="movieFolderFormat"
                          placeholder="<?= ViewEscape::escape(NamingFormat::MovieFolder->fallback()) ?>" value="<?= ViewEscape::escape($text(NamingFormat::MovieFolder)) ?>">
                <div class="settings-row-actions">
                    <label class="settings-check" data-tooltip="<?= ViewEscape::escape($automaticTip(NamingFormat::MovieFolder, 'Radarr', $radarrConnectionName)) ?>">
                        <input type="checkbox" id="naming-format-moviefolder-automatic"<?= $checked(NamingFormat::MovieFolder) ?>>
                        <span>Automatic</span>
                    </label>
                </div>
            </div>
        </div>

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
