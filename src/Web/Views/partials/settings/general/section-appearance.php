<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * The General Appearance section controls theme, tag chips, scrollbars, illustrations, time,
 * and format labels.
 * The timezone's Automatic choice shows what it resolves to under the
 * control, and `app/settings-automatic` shows and hides that line as the choice changes.
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(mixed): bool           $isBool Truthy-string test.
 * @var callable(string, bool): string  $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<array{value: string, label: string}> $themeOptions
 * @var list<array{value: string, label: string}> $timezoneOptions
 * @var string $storedTimezone
 * @var string $automaticTimezone
 */
?>
<section class="settings-section" id="appearance">
    <?= $sectionHead('appearance') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Theme</strong>
                <span class="settings-row-desc">The color scheme used on every page.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "general.theme",
                    "options" => $themeOptions,
                    "value" => Cast::toString($val('general.theme') ?? $def('general.theme')),
                ]) ?>"></div>
                <?php
                // What `app/theme-switch` reads the applied theme from. The save replaces it out
                // of band so this page follows the choice without a reload, and HTMX can only
                // replace an id the document already holds.
                $appliedTheme = Cast::toString($val('general.theme') ?? $def('general.theme'));
                $oob = false;
                include __DIR__ . '/applied-theme.php';
                ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Tag Chips</strong>
                <span class="settings-row-desc">Simple keeps chips neutral and shows each tag's color on its icon or a dot. Colorful fills each chip with its tag's color.</span>
            </div>
            <div class="settings-row-value">
                <?php
                $tagStyles = [
                    ["value" => "simple", "label" => "Simple"],
                    ["value" => "colorful", "label" => "Colorful"],
                ];
                // A value no option names shows as the default.
                $current = $val('ui.title_tag_style') ?? '';
                if (!in_array($current, array_column($tagStyles, 'value'), true)) {
                    $current = $def('ui.title_tag_style');
                }
                ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.title_tag_style",
                        "options" => $tagStyles,
                        "value" => $current,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-thin-scrollbars">Slim Scrollbars</strong>
                <span class="settings-row-desc">Scrollbars are drawn slim and in the theme's color instead of the full-width bar the operating system provides. They apply to every scrollable area except the media table, which follows <?= OptionName::html('Slim Table Scrollbars') ?> on the <?= OptionName::html('Media Table') ?> page.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.thin_scrollbars', $isBool($val('ui.thin_scrollbars') ?? $def('ui.thin_scrollbars'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-illustrations">Illustrations</strong>
                <span class="settings-row-desc">Robot illustrations appear in warning and danger dialogs, in <?= OptionName::html('Setup') ?>, and on empty screens, such as a media table with no results. Off shows the same dialogs and screens without the illustrations.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.illustrations', $isBool($val('ui.illustrations') ?? $def('ui.illustrations'))) ?>
            </div>
        </div>

        <div class="settings-row settings-row--align-start">
            <div class="settings-row-key">
                <strong id="setting-title-ui-mediainfo-friendly-labels">Friendly Format Labels</strong>
                <span class="settings-row-desc">Common format names appear across Tabularr, such as SRT for UTF-8 subtitles and MP3 for MPEG Audio Layer 3. Stored values and task processing keep the original format names.</span>
                <details class="reference-disclosure settings-mediainfo-labels settings-row-extra">
                    <summary>Show All Translations</summary>
                    <table class="data-table data-table--sm data-table--flush">
                        <thead>
                        <tr>
                            <th class="data-table__fit">Track</th>
                            <th>MediaInfo Reports</th>
                            <th>Shown As</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach (MediaInfoDisplayLabels::entries() as $labelEntry): ?>
                            <tr>
                                <th scope="row" class="data-table__fit"><?= ViewEscape::escape($labelEntry['kind']) ?></th>
                                <td><code class="code-token"><?= ViewEscape::escape($labelEntry['from']) ?></code></td>
                                <td><code class="code-token"><?= ViewEscape::escape($labelEntry['to']) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.mediainfo_friendly_labels', $isBool($val('ui.mediainfo_friendly_labels') ?? $def('ui.mediainfo_friendly_labels'))) ?>
            </div>
        </div>

        <?php // An action rather than a field. It sends no field, so it declares the key the settings search reaches it by, and its status line is the row's own.?>
        <div class="settings-row" data-setting-key="general.hidden_tips">
            <div class="settings-row-key">
                <strong>Hidden Tips</strong>
                <span class="settings-row-desc">Tips explain how to use a dialog or a page, such as how to select tracks in <?= OptionName::html('Edit Tracks') ?>, and the X button of a tip hides it in every browser. <?= OptionName::html('Show Hidden Tips Again') ?> shows every tip you hid.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <button type="button" class="btn"
                        hx-post="/notices/reset-help" hx-params="none"
                        hx-target="#hidden-tips-status" hx-swap="innerHTML"
                        hx-disabled-elt="this">Show Hidden Tips Again</button>
                <span class="settings-action-status" id="hidden-tips-status" aria-live="polite"></span>
            </div>
        </div>

    </div>
</section>
