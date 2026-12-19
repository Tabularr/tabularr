<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDefaultHint;
use App\Web\Presenters\ViewEscape;

/**
 * Custom Executable Paths section of the Media Tools settings page: one row per tool,
 * rendered from `$tools` in a loop. Every `tools.*_path` key is advanced, so the rows are
 * marked by hand and the section goes with the Show Advanced switch, and
 * `SettingsPageTest` exempts these keys from its literal scan for the same reason. All
 * variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, array{label: string, desc: string, path: string, resolved: string, status: string}> $tools
 * @var string $toolStatusHtml The tool's probe result for the row, pre-built by the controller.
 */
?>
<section class="settings-section" id="executables"<?= $tools !== [] ? ' data-advanced' : '' ?>>
    <?= $sectionHead('executables') ?>
    <div class="card">

        <?php foreach ($tools as $key => $tool): ?>
            <?php
            // The hint is the located executable, a different absolute path on every
            // machine, so the visual suite blanks it.
            $toolHint = SettingsDefaultHint::of($key, $tool['resolved'], environmentDerived: true);
            $toolStatusHtml = Cast::toString($tool['status']);
            ?>
            <div class="settings-row" data-advanced>
                <div class="settings-row-key">
                    <strong><?= ViewEscape::escape($tool['label']) ?></strong>
                    <span class="settings-row-desc"><?= OptionName::marked($tool['desc']) ?></span>
                </div>
                <div class="settings-row-value">
                    <div class="dir-status-wrap">
                        <div class="control-affix"<?= $toolHint->wrapperAttributesHtml ?>>
                            <input type="text" dir="auto" class="control control--mono settings-input-path" name="<?= ViewEscape::escape($key) ?>"
                                   value="<?= ViewEscape::escape($val($key) ?? '') ?>"<?= $toolHint->inputAttributesHtml ?>
                                   hx-post="/settings/validate-tool" hx-trigger="input changed delay:500ms"
                                   hx-params="<?= ViewEscape::escape($key) ?>" hx-target="next .dir-status" hx-swap="innerHTML">
                            <?= $toolHint->hintHtml ?>
                        </div>
                        <div class="dir-status"><?= $toolStatusHtml ?></div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>

    </div>
</section>
