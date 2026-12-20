<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Playback section of the Media Table settings page: previewing a file in the browser.
 *
 * The preferences only the preview player reads, all of them `db`-store registry keys:
 *
 *  - `ui.player_video_transcode`: what to do when the browser reports it cannot decode a
 *    file's video stream. "Always" runs a live H.264 encode on the server for as long as
 *    someone watches, so the default is to ask first.
 *  - `ui.player_default_volume`: the level a preview opens at, in percent.
 *  - `ui.player_transcode_resolution`: the height that conversion is capped at.
 *  - `ui.player_bitmap_subtitle_mode`: which renderer draws PGS/VobSub by default.
 *
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string        $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for
 *      a number field, as an int, or the given fallback when the key declares none.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $transcodeDirDefault Resolved directory used while the setting is blank.
 */
$transcodeDirDefault = Cast::toString($transcodeDirDefault ?? '');
?>
<section class="settings-section" id="playback">
    <?= $sectionHead('playback') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Transcode Folder</strong>
                <span class="settings-row-desc">Tabularr writes the videos it converts for playback in the browser to this folder. Blank uses the transcode folder under the data root.</span>
            </div>
            <div class="settings-row-value">
                <?php $transcodeHint = SettingsDefaultHint::of(
                    'transcode_dir',
                    $transcodeDirDefault,
                    // Resolves against this install's data root. See the flag's docblock.
                    environmentDerived: true,
                ); ?>
                <div class="dir-status-wrap">
                    <div class="control-join settings-directory-control" data-directory-control>
                        <div class="control-affix"<?= $transcodeHint->wrapperAttributesHtml ?>>
                            <input type="text" dir="auto" class="control control--mono settings-input-path" name="transcode_dir"
                                   value="<?= ViewEscape::escape($val('transcode_dir') ?? '') ?>"<?= $transcodeHint->inputAttributesHtml ?>
                                   hx-post="/settings/validate-directory" hx-trigger="input changed delay:500ms"
                                   hx-params="transcode_dir" hx-target="#transcode-dir-status">
                            <?= $transcodeHint->hintHtml ?>
                        </div>
                        <button type="button" class="btn btn--icon control-join__end settings-directory-picker"
                                data-directory-picker hidden
                                aria-label="Choose Transcode Folder" data-tooltip="Choose a folder">
                            <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="transcode-dir-status" class="dir-status"></div>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>When the Browser Cannot Play the Video</strong>
                <span class="settings-row-desc">Some browsers cannot play some video formats, such as H.265, which is also called HEVC. Tabularr can convert such a video to H.264 while you watch, which keeps the server's processor busy for as long as you watch.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.player_video_transcode') ?? $def('ui.player_video_transcode')); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "ui.player_video_transcode",
                    "options" => [
                        ["value" => "ask", "label" => "Ask Me Each Time"],
                        ["value" => "always", "label" => "Always Convert"],
                        ["value" => "never", "label" => "Never Convert"],
                    ],
                    "value" => $current,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Converted Video Size</strong>
                <span class="settings-row-desc">A converted video is made no larger than this size, and a smaller video keeps its own size. A smaller size eases the load on the server, most of all for 4K videos.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.player_transcode_resolution') ?? $def('ui.player_transcode_resolution')); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "ui.player_transcode_resolution",
                    "options" => [
                        ["value" => "source", "label" => "Source Resolution"],
                        ["value" => "1080p", "label" => "Up to 1080p"],
                        ["value" => "720p", "label" => "Up to 720p"],
                        ["value" => "480p", "label" => "Up to 480p"],
                    ],
                    "value" => $current,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Bitmap Subtitle Rendering</strong>
                <span class="settings-row-desc">The browser draws PGS and VobSub subtitles, which are pictures, at no cost to the server, or the server burns them into a converted video. A browser that has made its own choice keeps it.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.player_bitmap_subtitle_mode') ?? $def('ui.player_bitmap_subtitle_mode')); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "ui.player_bitmap_subtitle_mode",
                    "options" => [
                        ["value" => "js", "label" => "Browser Renderer"],
                        ["value" => "burn_preview", "label" => "Burn in at 480p"],
                        ["value" => "burn_full", "label" => "Burn in at Full Quality"],
                    ],
                    "value" => $current,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Starting Volume</strong>
                <span class="settings-row-desc">A preview opens at this volume. After that, the browser remembers the volume you last set.</span>
            </div>
            <div class="settings-row-value">
                <?php $volumeHint = SettingsDefaultHint::of(
                    'ui.player_default_volume',
                    $def('ui.player_default_volume'),
                ); ?>
                <div class="control-affix control-affix--with-unit"<?= $volumeHint->wrapperAttributesHtml ?>>
                    <input type="number" class="control" name="ui.player_default_volume"
                           min="<?= $bound('ui.player_default_volume', 'min', '0') ?>"
                           max="<?= $bound('ui.player_default_volume', 'max', '100') ?>"
                           value="<?= ViewEscape::escape($val('ui.player_default_volume')) ?>"<?= $volumeHint->inputAttributesHtml ?>>
                    <?= $volumeHint->hintHtml ?>
                    <?= SettingsUnitChip::html('percent') ?>
                </div>
            </div>
        </div>

    </div>
</section>
