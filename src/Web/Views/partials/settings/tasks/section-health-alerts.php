<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Health Alerts section of the Tasks settings page: whether a failed task raises a
 * warning, what dismissing it does to the runs it counts, and the size past which files
 * waiting for Accept or Reject raise one. All variables and closures
 * below are inherited from the page.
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
<section class="settings-section" id="health-alerts">
    <?= $sectionHead('health-alerts') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-alert-on-failure">Alert on Failure</strong>
                <span class="settings-row-desc">A warning appears in the top bar and on the <?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?> page when a task fails or completes with errors, and a reviewed run raises none. Dismissing the warning hides it until a newer task fails.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.alert_on_failure', $isBool($val('tasks.alert_on_failure') ?? $def('tasks.alert_on_failure'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Dismiss Action</strong>
                <span class="settings-row-desc">Dismissing a task warning marks the runs it counts as reviewed or leaves them unreviewed. <span class="option-name">Ask</span> offers both in a dialog each time.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "tasks.health_dismiss_review",
                        "options" => [
                                ["value" => "ask", "label" => "Ask"],
                                ["value" => "review", "label" => "Mark Reviewed"],
                                ["value" => "keep", "label" => "Dismiss Only"],
                        ],
                        "value" => Cast::toString($val('tasks.health_dismiss_review') ?? $def('tasks.health_dismiss_review')),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Staged Files Size</strong>
                <span class="settings-row-desc">A warning appears on the <?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?> page and in the top bar once the files waiting in <?= OptionName::html('Staged Files') ?> pass this size. 0 turns the warning off.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="tasks.staged.size_warning_gb"
                           min="<?= $bound('tasks.staged.size_warning_gb', 'min') ?>"
                           max="<?= $bound('tasks.staged.size_warning_gb', 'max') ?>"
                           value="<?= ViewEscape::escape($val('tasks.staged.size_warning_gb') ?? $def('tasks.staged.size_warning_gb')) ?>">
                    <?= SettingsUnitChip::html('GB') ?>
                </div>
            </div>
        </div>

    </div>
</section>
