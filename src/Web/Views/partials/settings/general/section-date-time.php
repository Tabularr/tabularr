<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\ViewEscape;

/**
 * Date and Time section of the General settings page: how times read, and the timezone they
 * and the schedules follow. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<array{value: string, label: string}> $timezoneOptions
 * @var string $storedTimezone
 * @var string $automaticTimezone
 */
?>
<section class="settings-section" id="date-time">
    <?= $sectionHead('date-time') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Time Display</strong>
                <span class="settings-row-desc"><?= OptionLines::html('Times across Tabularr show in this form. Pointing at most times shows the other form in a tooltip: the absolute time under Relative, and the relative time under the other choices.', [
                    'Relative' => 'shows 3 hours ago.',
                    'Absolute' => 'shows 2026-05-31 14:22:00.',
                    'Local Format' => 'shows May 31, 2026, 2:22 PM, written in the language of your browser.',
                ]) ?></span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= ViewEscape::jsonAttribute([
                    "name" => "general.date_format",
                    "options" => [
                        ["value" => "relative", "label" => "Relative"],
                        ["value" => "iso", "label" => "Absolute"],
                        ["value" => "locale", "label" => "Local Format"],
                    ],
                    "value" => Cast::toString($val('general.date_format') ?? $def('general.date_format')),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Timezone</strong>
                <span class="settings-row-desc">Absolute timestamps and schedules use this timezone, and stored data stays in UTC. <span class="option-name">Automatic</span> uses this server's timezone, so every viewer sees the same times.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div data-combo="<?= ViewEscape::jsonAttribute([
                    "name" => "general.timezone",
                    "options" => $timezoneOptions,
                    "value" => $storedTimezone,
                ]) ?>"></div>
                <?= Callout::html(
                    'This server: ' . ViewEscape::escape($automaticTimezone),
                    icon: Icon::StatusInfo,
                    small: true,
                    attributes: [
                        'data-automatic-resolved-for' => 'general.timezone',
                        'data-automatic-value' => SettingsRegistry::AUTO,
                        'hidden' => $storedTimezone !== SettingsRegistry::AUTO,
                    ],
                ) ?>
            </div>
        </div>

    </div>
</section>
