<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\ViewEscape;

/**
 * Working Directory section of the Tasks settings page: where a task writes its
 * output before it replaces the original. The warning under the placement control shows
 * for Custom Directory alone, and `app/settings-tools` follows the choice as it changes. Its
 * text is static rather than a stat of the media and temp directories at render time, which
 * hangs on an offline share. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $tempDirDefault
 */
$placement = Cast::toString($val('temp_placement') ?? $def('temp_placement'));
$tempDirHint = SettingsDefaultHint::of(
        'temp_dir',
        $tempDirDefault,
        // Resolves against this install's data root, which differs between two checkouts.
        environmentDerived: true,
);
?>
<section class="settings-section" id="working-directory">
    <?= $sectionHead('working-directory') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Working File Location</strong>
                <span class="settings-row-desc"><?= OptionLines::html('A finished file is written here before it replaces the original.', [
                    'Beside the File' => 'writes the output into a .tmp folder next to the file being processed, so the finished result is renamed into place.',
                    'Custom Directory' => 'is as fast only when it is on the same drive as the library.',
                ]) ?></span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div id="temp-placement" data-combo="<?= ViewEscape::jsonAttribute([
                        "name" => "temp_placement",
                        "options" => [
                                ["value" => "beside", "label" => "Beside the File"],
                                ["value" => "custom", "label" => "Custom Directory"],
                        ],
                        "value" => $placement,
                ]) ?>"></div>
                <?= Callout::html(
                    'On a different drive every finished file is copied across drives.',
                    CalloutTone::Warning,
                    Icon::StatusWarning,
                    small: true,
                    attributes: ['id' => 'temp-placement-warning', 'hidden' => $placement !== 'custom'],
                ) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Temp Directory</strong>
                <span class="settings-row-desc">The folder Custom Directory writes each output to. Tabularr also keeps its own working files here, such as the tracks it extracts to read, whatever the location above. Blank keeps those in the folder shown, and is not allowed with Custom Directory.</span>
            </div>
            <div class="settings-row-value">
                <div class="dir-status-wrap">
                    <div class="control-join settings-directory-control" data-directory-control>
                        <div class="control-affix"<?= $tempDirHint->wrapperAttributesHtml ?>>
                            <input type="text" id="temp-dir" class="control control--mono settings-input-path" name="temp_dir"
                                   value="<?= ViewEscape::escape($val('temp_dir') ?? '') ?>"<?= $tempDirHint->inputAttributesHtml ?>
                                   hx-post="/settings/validate-directory" hx-trigger="input changed delay:500ms"
                                   hx-params="temp_dir" hx-target="#temp-dir-status">
                            <?= $tempDirHint->hintHtml ?>
                        </div>
                        <button type="button" class="btn btn--icon control-join__end settings-directory-picker"
                                data-directory-picker hidden
                                aria-label="Choose Temp Directory" data-tooltip="Choose directory">
                            <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="temp-dir-status" class="dir-status"></div>
                </div>
            </div>
        </div>

        <div class="settings-row"<?= $adv('transfer.verify_full_hash') ?>>
            <div class="settings-row-key">
                <strong id="setting-title-transfer-verify-full-hash">Full Hash Verification</strong>
                <span class="settings-row-desc">A finished file copied to another drive is read back in full and compared to the original. It is off by default, because the length and eight sampled slices of every such copy are compared anyway.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('transfer.verify_full_hash', $isBool($val('transfer.verify_full_hash') ?? $def('transfer.verify_full_hash'))) ?>
            </div>
        </div>

    </div>
</section>
