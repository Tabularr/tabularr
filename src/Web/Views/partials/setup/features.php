<?php
declare(strict_types=1);

use App\Web\Config\Feature;
use App\Web\Config\FeatureControl;
use App\Web\Config\FeatureSetting;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LanguageListField;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupStep;
use App\Web\ValueCatalogs\CatalogEntry;

/**
 * Features, step 6: one card per {@see Feature} with its settings as rows, the switch that turns
 * the feature on and off first, drawn from the same names as its Settings page with the short
 * descriptions a new person needs, {@see FeatureSetting::setupDescription()}.
 * Save posts to `/setup/features/save`, and a switch that is off posts nothing, which the save
 * reads as off. The rows below a feature's switch dim while it is off, because they do nothing
 * then. A feature with two switches, the wrong episode guard, has no other rows, so neither of
 * its switches dims. A feature whose connection is not there says what it needs in place of its
 * rows, and posts each setting as it stands, so the save keeps them.
 *
 * @var SetupStep $step
 * @var bool $firstRun
 * @var array{features: list<array{feature: Feature, on: bool, rows: list<array{setting: FeatureSetting, value: string, on: bool}>, needs: string}>, languages: list<CatalogEntry>} $features
 */
?>
<form class="setup-stack setup-stack--loose" data-setup-form data-save-url="/setup/features/save">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count"><?= ViewEscape::escape($step->countLine()) ?></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p><?= $step->stepLeadHtml() ?></p>
        </div>
    </div>

    <?php foreach ($features['features'] as $entry): ?>
        <?php
        /** @var Feature $feature */
        $feature = $entry['feature'];
        $switchKeys = array_map(static fn(FeatureSetting $switch): string => $switch->key, $feature->switches());
        ?>
        <section class="setup-section" data-setup-feature="<?= ViewEscape::escape($feature->value) ?>">
            <h3 class="setup-section__title"><?= ViewEscape::escape($feature->label()) ?></h3>
            <p class="setup-section__desc"><?= $feature->leadHtml() ?></p>
            <?php if ($entry['needs'] !== ''): ?>
                <div class="card setup-rows">
                    <div class="setup-row" data-setup-needs>
                        <div class="setup-row__key"><span class="setup-row__desc"><?= ViewEscape::escape($entry['needs']) ?></span></div>
                    </div>
                </div>
                <?php foreach ($entry['rows'] as $row): ?>
                    <?php if ($row['setting']->control !== FeatureControl::Switch || $row['on']): ?>
                        <input type="hidden" name="<?= ViewEscape::escape($row['setting']->key) ?>" value="<?= ViewEscape::escape($row['setting']->control === FeatureControl::Switch ? '1' : $row['value']) ?>">
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="card setup-rows">
                    <?php foreach ($entry['rows'] as $row): ?>
                        <?php
                        $setting = $row['setting'];
                        $labelId = 'setup-feature-' . str_replace(['.', '_'], '-', $setting->key);
                        $isSwitch = in_array($setting->key, $switchKeys, true);
                        ?>
                        <div class="setup-row" data-setting-key="<?= ViewEscape::escape($setting->key) ?>"<?= $isSwitch ? '' : ' data-setup-muted-when="' . ViewEscape::escape($switchKeys[0]) . '="' ?>>
                            <div class="setup-row__key">
                                <span class="setup-row__label" id="<?= ViewEscape::escape($labelId) ?>"><?= ViewEscape::escape($setting->label) ?></span>
                                <span class="setup-row__desc"><?= Feature::wordsHtml($setting->setupDescription()) ?></span>
                            </div>
                            <div class="setup-row__value">
                                <?php if ($setting->control === FeatureControl::Languages): ?>
                                    <?= LanguageListField::html(
                                        id: $labelId . '-field',
                                        class: 'setup-languages',
                                        name: $setting->key,
                                        value: $row['value'],
                                        label: $setting->label,
                                        languages: $features['languages'],
                                    ) ?>
                                <?php elseif ($setting->control === FeatureControl::Choice): ?>
                                    <div data-combo="<?= ViewEscape::jsonAttribute([
                                        'name' => $setting->key,
                                        'options' => $setting->choices,
                                        'value' => $setting->choiceOf($row['value']) ?? ($setting->choices[0]['value'] ?? ''),
                                        'ariaLabel' => $setting->label,
                                    ]) ?>"></div>
                                <?php else: ?>
                                    <?= ToggleSwitch::html($row['on'], ['name' => $setting->key, 'value' => '1', 'aria-labelledby' => $labelId], small: true) ?>
                                <?php endif; ?>
                            </div>
                            <?php if ($setting->warning !== ''): ?>
                                <?= Callout::html(OptionName::marked($setting->warning), CalloutTone::Warning, small: true, extra: 'setup-row__setting-warning', tag: 'p', bodyTag: '') ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

    <?php include __DIR__ . '/later.php'; ?>
</form>
