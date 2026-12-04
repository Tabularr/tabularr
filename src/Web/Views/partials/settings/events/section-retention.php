<?php
declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Retention section of the Events settings page: the one number that says how long the
 * history is kept. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="retention">
    <?= $sectionHead('retention') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Event History Retention</strong>
                <span class="settings-row-desc"><?= OptionName::html('Prune History and Logs') ?> removes the events older than this.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="events.retention_days"
                           min="<?= $bound('events.retention_days', 'min') ?>"
                           max="<?= $bound('events.retention_days', 'max') ?>"
                           value="<?= ViewEscape::escape($val('events.retention_days') ?? $def('events.retention_days')) ?>">
                    <?= SettingsUnitChip::html('days') ?>
                </div>
            </div>
        </div>

    </div>
</section>
