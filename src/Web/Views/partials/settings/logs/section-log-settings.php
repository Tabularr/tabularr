<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Log Settings section of the Logs settings page: the minimum level, the rotation size
 * and the archive retention, and the log directory as a read-only field, because it is
 * set in config.json and a change takes effect after a restart. All variables and
 * closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string ...): string    $adv    Advanced-row marker from `_advanced.php`.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<array{value: string, label: string}> $logLevelOptions
 * @var string $shownLogDir The log directory as shown for this machine, or "Not configured".
 */
?>
<section class="settings-section" id="log-settings">
    <?= $sectionHead('log-settings') ?>
    <div class="card">

        <div class="settings-row" data-setting-key="minimum_log_level">
            <div class="settings-row-key">
                <strong>Minimum Log Level</strong>
                <span class="settings-row-desc">Only messages at or above this level are written to the log files.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                    'name' => 'minimum_log_level',
                    'options' => $logLevelOptions,
                    'value' => $val('minimum_log_level') ?? $def('minimum_log_level'),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('logging.max_log_file_mb') ?>>
            <div class="settings-row-key">
                <strong>Max Log File Size</strong>
                <span class="settings-row-desc">A log file that reaches this size, or holds a week of lines, is compressed to a .gz archive and a new file is started.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="logging.max_log_file_mb"
                           min="<?= $bound('logging.max_log_file_mb', 'min') ?>"
                           max="<?= $bound('logging.max_log_file_mb', 'max') ?>"
                           value="<?= ViewEscape::escape($val('logging.max_log_file_mb') ?? $def('logging.max_log_file_mb')) ?>">
                    <?= SettingsUnitChip::html('MB') ?>
                </div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('logging.retention_days') ?>>
            <div class="settings-row-key">
                <strong>Log Retention</strong>
                <span class="settings-row-desc">Log archives, and log files nothing has written to, are deleted once older than this. 0 keeps them forever.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="logging.retention_days"
                           min="<?= $bound('logging.retention_days', 'min') ?>"
                           max="<?= $bound('logging.retention_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('logging.retention_days') ?? $def('logging.retention_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

        <div class="settings-row" data-setting-key="logs.directory">
            <div class="settings-row-key">
                <strong>Log Folder</strong>
                <span class="settings-row-desc">The log files are written here. This folder is set in config.json, and a change takes effect after Tabularr restarts.</span>
            </div>
            <div class="settings-row-value">
                <?php // The directory is wherever this install's data root is, so the visual
                      // suite blanks the value and keeps the box.?>
                <div class="control-affix control-affix--readonly settings-readonly" data-tooltip="Read only">
                    <input type="text" dir="auto" class="control control--mono settings-input-path" value="<?= ViewEscape::escape($shownLogDir) ?>"
                           readonly aria-label="Log folder" data-visual-nondeterministic="value">
                    <span class="control-affix__lock" aria-label="Read only"><i class="<?= Icon::Locked->classes() ?>" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>

    </div>
</section>
