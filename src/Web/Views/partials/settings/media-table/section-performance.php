<?php
declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Performance section of the Media Table settings page: load order and background
 * recalculation. Every row is advanced, so the section goes with the Show advanced switch.
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for
 *      a number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="performance" data-advanced>
    <?= $sectionHead('performance') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('ui.defer_initial_table_load') ?>>
            <div class="settings-row-key">
                <strong id="setting-title-ui-defer-initial-table-load">Defer Initial Table Load</strong>
                <span class="settings-row-desc">The <?= OptionName::html('Media Table') ?> page shows its frame first and loads the rows of the table after it, so the page appears sooner on a slow connection. It applies when the page opens at its plain address, outside <?= OptionName::html('Tree View') ?>.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.defer_initial_table_load', $isBool($val('ui.defer_initial_table_load') ?? $def('ui.defer_initial_table_load'))) ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('ui.library_stats_ttl_minutes') ?>>
            <div class="settings-row-key">
                <strong>Library Statistics Refresh Interval</strong>
                <?php // The default is not restated here. The field carries it as a hint, and a
                // second copy would drift when the registry value moves.?>
                <span class="settings-row-desc">Library statistics older than this are worked out again in the background when the library's drawer shows them, and the older figures show until the new ones are ready.</span>
                <div class="settings-row-extra settings-row-actions">
                    <button type="button" class="btn btn--sm"
                            hx-post="/settings/library-stats/recalculate"
                            hx-target="next .dir-status"
                            hx-swap="innerHTML"
                            hx-disabled-elt="this">
                        Recalculate Now
                    </button>
                    <div class="dir-status"></div>
                </div>
            </div>
            <div class="settings-row-value">
                <?php $statsTtlHint = SettingsDefaultHint::of(
                        'ui.library_stats_ttl_minutes',
                        $def('ui.library_stats_ttl_minutes'),
                ); ?>
                <div class="control-affix control-affix--with-unit"<?= $statsTtlHint->wrapperAttributesHtml ?>>
                    <input type="number" class="control" name="ui.library_stats_ttl_minutes"
                           min="<?= $bound('ui.library_stats_ttl_minutes', 'min') ?>"
                           max="<?= $bound('ui.library_stats_ttl_minutes', 'max') ?>"
                           value="<?= ViewEscape::escape($val('ui.library_stats_ttl_minutes')) ?>"<?= $statsTtlHint->inputAttributesHtml ?>>
                    <?= $statsTtlHint->hintHtml ?>
                    <?= SettingsUnitChip::html('minutes') ?>
                </div>
            </div>
        </div>

    </div>
</section>
