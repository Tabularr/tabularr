<?php

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * A numeric setting that can instead be left on "Automatic".
 *
 * Shared by every auto-capable int setting so the control reads identically on every
 * page. See docs/CODING_STANDARDS.md on settings-page control language.
 *
 * The field posts one of two shapes. Two inputs share the key's name and one of them is
 * ever enabled, because a disabled input is not submitted:
 *
 *   - Automatic on: the hidden input posts the literal "auto" and the number is disabled.
 *   - Automatic off: the number posts its value and the hidden input is disabled.
 *
 * The hidden input is written first, so that if both were somehow enabled the later,
 * explicit value would win. The fallback fails towards the user's own number rather than
 * towards the app overriding it.
 *
 * With JavaScript off this still submits a consistent value. The server receives
 * whichever input was enabled at render time, so the page stops being able to change
 * mode rather than posting something malformed. `settings-automatic.js` only flips the
 * two `disabled` attributes.
 *
 * "Automatic" with no number beside it is indistinguishable from a hardcoded default the
 * user cannot see. The derivation comes from the same resolver the runtime uses
 * ({@see \App\Config\Automatic\AutomaticSettings}), so what is displayed here is what the
 * app is running with rather than a second implementation of the rule.
 *
 * The call site passes one `$autoField` array rather than several loose variables.
 * `SettingsPageTest` proves every declared key is rendered by its own page by scanning
 * the page source for the key next to a `name`, and partials are not scanned. A
 * `'name' => 'library_cache_size_mb'` entry at the call site is one of the four shapes it
 * recognizes, so the coverage gate keeps working with the markup factored out. Loose
 * `$autoFieldName = '...'` assignments would render correctly and drop the key out of
 * that proof.
 *
 * Expected variable:
 * @var array{
 *     name: string,
 *     value: string,
 *     isAuto: bool,
 *     resolved: ?\App\Config\Automatic\AutomaticValue,
 *     min: int|string,
 *     max: int|string,
 *     unit?: string
 * } $autoField
 */


$afName = ViewEscape::escape($autoField['name']);
$afIsAuto = (bool) $autoField['isAuto'];
$afUnit = Cast::toString($autoField['unit'] ?? '');
$afResolved = $autoField['resolved'] ?? null;
?>
<div class="auto-field" data-automatic-field>
    <label class="auto-field__mode settings-check">
        <input type="checkbox"
               data-automatic-toggle
               aria-controls="<?= $afName ?>-number"
                <?= $afIsAuto ? 'checked' : '' ?>>
        <span>Automatic</span>
    </label>

    <div class="auto-field__manual">
        <input type="hidden"
               name="<?= $afName ?>"
               value="<?= ViewEscape::escape(SettingsRegistry::AUTO) ?>"
               data-automatic-sentinel
                <?= $afIsAuto ? '' : 'disabled' ?>>

        <div class="control-affix<?= trim($afUnit) !== '' ? ' control-affix--with-unit' : '' ?>">
            <input type="number" class="control"
                   id="<?= $afName ?>-number"
                   name="<?= $afName ?>"
                   data-automatic-number
                   min="<?= ViewEscape::escape($autoField['min']) ?>"
                   max="<?= ViewEscape::escape($autoField['max']) ?>"
                   value="<?= ViewEscape::escape($autoField['value']) ?>"
                    <?= $afIsAuto ? 'disabled' : '' ?>>
            <?= SettingsUnitChip::html($afUnit) ?>
        </div>
    </div>

    <?php if ($afResolved !== null): ?>
        <?= Callout::open(icon: Icon::StatusInfo, small: true, attributes: ['data-automatic-resolved' => true, 'hidden' => !$afIsAuto]) ?>
            <span>
                Currently <strong><?= ViewEscape::escape($afResolved->value) ?><?= $afUnit !== '' ? ' ' . ViewEscape::escape($afUnit) : '' ?></strong>,
                <?= ViewEscape::escape($afResolved->derivation) ?>.
            </span>
        <?= Callout::close() ?>
    <?php endif; ?>
</div>
