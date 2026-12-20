<?php
declare(strict_types=1);
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * File Use Checks section of the Tasks settings page: how a file still being written is
 * told from a finished one. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<string> $encoderConnectionNames The enabled encoder connections the queue check asks.
 * @var string $encoderUnreadyText The enabled encoder connections with no API key, in words, or empty.
 * @var string $encoderQueueDescriptionHtml The Encoder Queue Check description, built below from escaped names.
 */
?>
<section class="settings-section" id="file-use-checks">
    <?= $sectionHead('file-use-checks') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-file-use-mtime-enabled">Check Modification Time</strong>
                <span class="settings-row-desc">A recently modified file is skipped unless Tabularr can prove the write already finished.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.file_use.mtime_enabled', $isBool($val('tasks.file_use.mtime_enabled') ?? $def('tasks.file_use.mtime_enabled'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-file-use-completeness-enabled">Check Copy Completeness</strong>
                <span class="settings-row-desc">FFmpeg reads the last second of a recently modified video or audio file, to tell an incomplete copy from a finished file. It needs <span class="option-name">Check Modification Time</span>.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.file_use.completeness_enabled', $isBool($val('tasks.file_use.completeness_enabled') ?? $def('tasks.file_use.completeness_enabled'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-file-use-encoder-sibling-enabled">Check Encoder Output</strong>
                <span class="settings-row-desc">A file is skipped while an encoder's output file exists beside it, named like the file with the <?= OptionName::html('Encoder Prepended Character') ?> in front. It is off by default.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.file_use.encoder_sibling_enabled', $isBool($val('tasks.file_use.encoder_sibling_enabled') ?? $def('tasks.file_use.encoder_sibling_enabled'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Encoder Prepended Character</strong>
                <span class="settings-row-desc">The character your encoder prepends to the original filename while writing, such as a dot.</span>
            </div>
            <div class="settings-row-value">
                <input type="text" class="control" name="tasks.file_use.encoder_sibling_prefix" maxlength="1"
                       value="<?= ViewEscape::escape($val('tasks.file_use.encoder_sibling_prefix') ?? $def('tasks.file_use.encoder_sibling_prefix')) ?>">
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Encoder Queue Check</strong>
                <?php
                $encoders = array_map(ViewEscape::escape(...), $encoderConnectionNames);
                $encoderList = ListWords::joined($encoders);
                $encoderQueueDescriptionHtml = $encoderList !== ''
                    ? 'Files that ' . $encoderList . (count($encoders) > 1 ? ' have' : ' has') . ' in progress are skipped, and with <span class="option-name">In Progress and Queued</span> so are the files waiting in ' . (count($encoders) > 1 ? 'their queues' : 'its queue') . '. A queued file is safe to change, because the encoder processes the changed file later.'
                    : ($encoderUnreadyText !== ''
                        ? ViewEscape::escape(ucfirst($encoderUnreadyText))
                        : 'No enabled Tdarr, Unmanic, or FileFlows connection is configured') . ', so this check makes no network request.';
                ?>
                <span class="settings-row-desc"><?= $encoderQueueDescriptionHtml ?></span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "tasks.file_use.processing_scope",
                        "options" => [
                                ["value" => "off", "label" => "Off"],
                                ["value" => "in_progress", "label" => "Files in Progress"],
                                ["value" => "queued", "label" => "In Progress and Queued"],
                        ],
                        "value" => Cast::toString($val('tasks.file_use.processing_scope') ?? $def('tasks.file_use.processing_scope')),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-file-use-playback-enabled">Check Media Server Playback</strong>
                <span class="settings-row-desc">A file playing in Plex, Jellyfin, or Emby is skipped until playback ends, paused playback included. A media server that does not answer counts as playing nothing.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.file_use.playback_enabled', $isBool($val('tasks.file_use.playback_enabled') ?? $def('tasks.file_use.playback_enabled'))) ?>
            </div>
        </div>

    </div>
</section>
