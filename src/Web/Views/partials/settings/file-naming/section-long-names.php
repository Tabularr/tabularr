<?php
declare(strict_types=1);

use App\Config\Automatic\AutomaticValue;
use App\Config\SettingsRegistry;
use App\Core\Files\LongNameMode;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Long Name Handling section of the File Naming settings page: what a task does with a name past
 * the limit of a file name, which is 255 characters on a local Windows drive and 255 bytes
 * elsewhere, or past the Windows Path Limit. The path limit row shows only while the resolved choice is Fit Windows Paths, which
 * `initResolvedChoiceRows()` keeps in step. The descriptions of the options are literals, which is
 * what the settings search reads, so they name both units rather than the host's, except
 * Automatic's, which says what Automatic picks on this computer.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry bound for a key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var AutomaticValue $longNamesAutomatic What Automatic resolves to on this host.
 */

$storedLongNames = Cast::toString($val('library.long_names') ?? $def('library.long_names'));
$resolvedLongNames = $storedLongNames === SettingsRegistry::AUTO ? $longNamesAutomatic->value : $storedLongNames;
$pathLimitShown = $resolvedLongNames === LongNameMode::FitWindowsPaths->value;
?>
<section class="settings-section" id="long-names">
    <?= $sectionHead('long-names') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Long Name Handling</strong>
                <span class="settings-row-desc">A file name holds at most 255 characters on a local Windows drive and 255 bytes on Linux, on macOS, and on a network share, and a video's name leaves room in them for the names of its sidecar files, such as subtitles. A cut keeps the episode number, year, quality, tags, release group, extension, and folder names whole, and shortens the show name too once the episode title reaches its minimum.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div data-combo="<?= SettingsDropdown::attribute([
                    "name" => "library.long_names",
                    "options" => [
                        ["value" => SettingsRegistry::AUTO, "label" => "Automatic", "description" => 'Picks ' . NameMark::plain($longNamesAutomatic->derivation) . '.'],
                        ["value" => LongNameMode::Refuse->value, "label" => "Refuse", "description" => 'Stops a task before it writes a file name past the limit.'],
                        ["value" => LongNameMode::FitFileNames->value, "label" => "Fit File Names", "description" => 'Cuts the episode title or the movie title, or the end of a file name with no title, until the file name is within the limit, and marks the cut with three dots.'],
                        ["value" => LongNameMode::FitWindowsPaths->value, "label" => "Fit Windows Paths", "description" => 'Cuts the file name as Fit File Names does, and then further, until the whole path, folders included, is within the Windows Path Limit.'],
                    ],
                    "value" => $storedLongNames,
                ]) ?>"></div>
                <?= Callout::html(
                    ViewEscape::escape($longNamesAutomatic->derivation),
                    icon: Icon::StatusInfo,
                    small: true,
                    attributes: [
                        'data-automatic-resolved-for' => 'library.long_names',
                        'data-automatic-value' => SettingsRegistry::AUTO,
                        'hidden' => $storedLongNames !== SettingsRegistry::AUTO,
                    ],
                ) ?>
            </div>
        </div>

        <div class="settings-row"
             data-resolved-choice-for="library.long_names"
             data-resolved-choice-shows="<?= ViewEscape::escape(LongNameMode::FitWindowsPaths->value) ?>"
             data-automatic-value="<?= ViewEscape::escape(SettingsRegistry::AUTO) ?>"
             data-automatic-resolves-to="<?= ViewEscape::escape($longNamesAutomatic->value) ?>"<?= $pathLimitShown ? '' : ' hidden' ?>>
            <div class="settings-row-key">
                <strong>Windows Path Limit</strong>
                <span class="settings-row-desc">The longest path that a Windows computer opens, counted from its drive letter. When Tabularr runs on another system, the drive letter comes from the <?= OptionName::html('Client Path Translation') ?> section of the <?= OptionName::html(SettingsPath::MediaTable->value) ?> page. 259 suits a Windows computer without long path support.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="library.windows_path_limit"
                           min="<?= $bound('library.windows_path_limit', 'min') ?>"
                           max="<?= $bound('library.windows_path_limit', 'max') ?>"
                           value="<?= ViewEscape::escape($val('library.windows_path_limit') ?? $def('library.windows_path_limit')) ?>">
                    <?= SettingsUnitChip::html('characters') ?>
                </div>
            </div>
        </div>

    </div>
</section>
