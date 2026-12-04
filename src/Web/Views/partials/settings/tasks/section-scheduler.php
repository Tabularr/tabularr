<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Presenters\SettingsUnitChip;

/**
 * Scheduler section of the Tasks settings page: the shortest interval a schedule may be saved
 * with, and whether a schedule missed while Tabularr was stopped runs after startup. Both hold
 * for the built-in schedules on System Schedules and the person's own on Schedules, and both wait
 * for the page's Save, as every row of the page does. All variables and closures below are
 * inherited from the page, and neither row is advanced, so both show with Show Advanced off.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */

?>
<section class="settings-section" id="scheduler">
    <?= $sectionHead('scheduler') ?>
    <div class="card">
        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-schedules-minimum-interval-minutes">Minimum Interval</strong>
                <span class="settings-row-desc">
                    A schedule saved with a shorter interval than this is refused. A schedule
                    already set below it keeps its interval until someone edits it.
                </span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="schedules.minimum_interval_minutes"
                           min="<?= $bound('schedules.minimum_interval_minutes', 'min', '1') ?>"
                           max="<?= $bound('schedules.minimum_interval_minutes', 'max', '1440') ?>"
                           value="<?= (int) ($val('schedules.minimum_interval_minutes') ?? $def('schedules.minimum_interval_minutes')) ?>"
                           aria-labelledby="setting-title-schedules-minimum-interval-minutes">
                    <?= SettingsUnitChip::html('minutes') ?>
                </div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-schedules-run-missed-on-startup">Run Missed Schedules After Startup</strong>
                <span class="settings-row-desc">
                    A missed schedule runs once, about <?= SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_MINUTES ?>&nbsp;minutes after
                    startup. If its next regular run is less than an hour away, it waits for that instead.
                </span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('schedules.run_missed_on_startup', $isBool($val('schedules.run_missed_on_startup') ?? $def('schedules.run_missed_on_startup'))) ?>
            </div>
        </div>
    </div>
</section>
