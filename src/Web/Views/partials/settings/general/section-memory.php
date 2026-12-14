<?php
declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Memory section of the General settings page: the memory breakdown and the idle
 * release. Every row is advanced, so the section goes with the Show Advanced switch.
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool           $isBool Truthy-string test.
 * @var callable(string, bool): string  $toggle Renders a toggle control.
 * @var callable(string ...): string    $adv    Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="memory"<?= $adv('general.memory_breakdown', 'memory.auto_release_enabled', 'memory.auto_release_idle_minutes') ?>>
    <?= $sectionHead('memory') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('general.memory_breakdown') ?>>
            <div class="settings-row-key">
                <strong id="setting-title-general-memory-breakdown">Memory Breakdown</strong>
                <span class="settings-row-desc">The memory panel in the top bar shows how much memory each part of Tabularr uses. It is off by default, because while it is on, the panel asks the server each time it opens.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('general.memory_breakdown', $isBool($val('general.memory_breakdown') ?? $def('general.memory_breakdown'))) ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('memory.auto_release_enabled') ?>>
            <div class="settings-row-key">
                <strong id="setting-title-memory-auto-release-enabled">Idle Memory Release</strong>
                <span class="settings-row-desc">Tabularr gives its memory back to the system once nobody has used it for the time set in <?= OptionName::html('Idle Timeout') ?>: its web workers restart, and so does its background runner when it holds much more than when it started. The first page afterward is slightly slower while the caches fill again.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('memory.auto_release_enabled', $isBool($val('memory.auto_release_enabled') ?? $def('memory.auto_release_enabled'))) ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('memory.auto_release_idle_minutes') ?>>
            <div class="settings-row-key">
                <strong>Idle Timeout</strong>
                <span class="settings-row-desc">The web workers restart after Tabularr has gone this long without a page or an action, and the background runner gives its memory back then too, as soon as no task runs.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="memory.auto_release_idle_minutes"
                           min="<?= $bound('memory.auto_release_idle_minutes', 'min') ?>"
                           max="<?= $bound('memory.auto_release_idle_minutes', 'max') ?>"
                           value="<?= ViewEscape::escape($val('memory.auto_release_idle_minutes') ?? $def('memory.auto_release_idle_minutes')) ?>">
                    <?= SettingsUnitChip::html('minutes') ?>
                </div>
            </div>
        </div>

    </div>
</section>
