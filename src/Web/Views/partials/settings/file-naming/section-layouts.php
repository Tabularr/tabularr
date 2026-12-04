<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Filename Layouts section of the File Naming settings page: the Sonarr episode and
 * Radarr movie formats the version tag is placed in, then the full preview. Each layout is
 * a wide block: the layout, then an Automatic checkbox, a Pull button and a status line.
 * Automatic pulls the format from the connection, and typing into the layout turns it off.
 * The preview reads the Version Tag fields as well as these. All variables and closures
 * below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $sonarrConnectionName
 * @var string $radarrConnectionName
 * @var array{previewHtml: string, sampleHtml: string, warningHtml: string, hasServarrConnection: bool} $versionTag
 */
$sonarrSource = Cast::toString($val('library.sonarr_layout_source') ?? 'automatic');
$radarrSource = Cast::toString($val('library.radarr_layout_source') ?? 'automatic');
?>
<section class="settings-section" id="layouts">
    <?= $sectionHead('layouts') ?>
    <div class="card">

        <div class="settings-row settings-row--block">
            <div class="settings-row-key">
                <strong>Sonarr Episode Layout</strong>
                <span class="settings-row-desc">The version tag goes where this layout holds <?= OptionName::html('Custom Formats') ?>, unless Placement names another place, and Long Name Handling reads it to find the title in a name. Automatic copies Sonarr's Standard Episode Format setting from <?= ViewEscape::escape($sonarrConnectionName !== '' ? $sonarrConnectionName : 'the first usable Sonarr connection') ?> when a Sonarr connection is saved and each time Prune History and Logs runs.</span>
                <details class="settings-row-extra settings-token-ref">
                    <summary>Sonarr Token Reference</summary>
                    <div class="settings-token-ref-grid">
                        <span><code>{Series TitleYear}</code>: series name and year</span>
                        <span><code>{season:00}</code> / <code>{episode:00}</code>: padded numbers</span>
                        <span><code>{[Custom Formats]}</code>: custom format names</span>
                        <span><code>{[Quality Full]}</code>: quality</span>
                        <span><code>{-Release Group}</code>: release group</span>
                    </div>
                </details>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.sonarr_layout_source" value="<?= ViewEscape::escape($sonarrSource) ?>">
                <textarea id="sonarr-episode-layout" name="library.sonarr_episode_filename_layout"
                          class="control control--mono settings-input-path js-version-tag-field" rows="3"><?= ViewEscape::escape($val('library.sonarr_episode_filename_layout') ?? $def('library.sonarr_episode_filename_layout')) ?></textarea>
                <div class="settings-row-actions">
                    <label class="settings-check">
                        <input type="checkbox" id="sonarr-layout-automatic"<?= $sonarrSource !== 'manual' ? ' checked' : '' ?>>
                        <span>Automatic</span>
                    </label>
                    <button type="button" class="btn btn--sm" data-layout-pull="sonarr"<?= $sonarrConnectionName === '' ? ' disabled' : '' ?>>Pull Sonarr</button>
                    <div id="sonarr-layout-pull-status" class="filename-layout-pull-status" role="status" aria-live="polite"></div>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block">
            <div class="settings-row-key">
                <strong>Radarr Movie Layout</strong>
                <span class="settings-row-desc">The version tag goes where this layout holds <?= OptionName::html('Custom Formats') ?>, unless Placement names another place, and Long Name Handling reads it to find the title in a name. Automatic copies Radarr's Standard Movie Format setting from <?= ViewEscape::escape($radarrConnectionName !== '' ? $radarrConnectionName : 'the first usable Radarr connection') ?> when a Radarr connection is saved and each time Prune History and Logs runs.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="hidden" name="library.radarr_layout_source" value="<?= ViewEscape::escape($radarrSource) ?>">
                <textarea id="radarr-movie-layout" name="library.radarr_movie_filename_layout"
                          class="control control--mono settings-input-path js-version-tag-field" rows="3"><?= ViewEscape::escape($val('library.radarr_movie_filename_layout') ?? $def('library.radarr_movie_filename_layout')) ?></textarea>
                <div class="settings-row-actions">
                    <label class="settings-check">
                        <input type="checkbox" id="radarr-layout-automatic"<?= $radarrSource !== 'manual' ? ' checked' : '' ?>>
                        <span>Automatic</span>
                    </label>
                    <button type="button" class="btn btn--sm" data-layout-pull="radarr"<?= $radarrConnectionName === '' ? ' disabled' : '' ?>>Pull Radarr</button>
                    <div id="radarr-layout-pull-status" class="filename-layout-pull-status" role="status" aria-live="polite"></div>
                </div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="file_naming.preview">
            <div class="settings-row-key">
                <strong>Preview</strong>
                <span class="settings-row-desc">These four sample names are written as the <?= OptionName::html('Version Tag') ?> section and these layouts write them. A name with no quality and no brackets gets a tag only when <?= OptionName::html('Placement') ?> is <?= OptionName::html('Before Release Group') ?> or <?= OptionName::html('End of Filename') ?>.</span>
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
