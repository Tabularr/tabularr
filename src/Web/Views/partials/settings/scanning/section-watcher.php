<?php
declare(strict_types=1);

use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Filesystem Watcher section of the Scanning settings page. Its one row is advanced, so
 * the section goes with the Show advanced switch. All variables and closures below are
 * inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="watcher"<?= $adv('library.watch_debounce_seconds') ?>>
    <?= $sectionHead('watcher') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('library.watch_debounce_seconds') ?>>
            <div class="settings-row-key">
                <strong>Watch Debounce</strong>
                <span class="settings-row-desc">A watched folder waits this many seconds of quiet after a detected change before it starts the scan.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="library.watch_debounce_seconds"
                           min="<?= $bound('library.watch_debounce_seconds', 'min') ?>"
                           max="<?= $bound('library.watch_debounce_seconds', 'max') ?>"
                           value="<?= ViewEscape::escape($val('library.watch_debounce_seconds') ?? $def('library.watch_debounce_seconds')) ?>">
                    <?= SettingsUnitChip::html('seconds') ?>
                </div>
            </div>
        </div>

    </div>
</section>
