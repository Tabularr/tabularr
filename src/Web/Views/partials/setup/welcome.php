<?php
declare(strict_types=1);

use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupStep;

/**
 * Welcome: what the setup does, and the theme as three cards with a small picture. A pick
 * shows on the whole app at once, and the step's commit or Save writes `general.theme`
 * through the General page's save.
 *
 * @var SetupStep $step
 * @var list<array{value: string, label: string, desc: string, checked: bool}> $themes
 */
?>
<form class="setup-welcome" data-setup-form data-save-url="/settings/general/save">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count" aria-hidden="true"></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p>Seven short steps connect your apps, find your libraries, choose the features you want, and run the first scan. Each step saves on its own, any step can be skipped, and <?= OptionName::html('Setup') ?> stays in <?= OptionName::html('Settings') ?> for whenever you want to change something.</p>
        </div>
    </div>
    <fieldset class="setup-welcome__theme">
        <legend class="setup-section__title">Theme</legend>
        <div class="setup-theme-cards">
            <?php foreach ($themes as $theme): ?>
                <label class="choice-card choice-card--with-desc setup-theme-card">
                    <input type="radio" name="general.theme" value="<?= ViewEscape::escape($theme['value']) ?>"<?= $theme['checked'] ? ' checked' : '' ?> data-action-change="setup.preview-theme">
                    <span class="choice-card__body">
                        <span class="setup-swatch setup-swatch--<?= ViewEscape::escape($theme['value']) ?>" aria-hidden="true"><span class="setup-swatch__bar"></span><span class="setup-swatch__line"></span><span class="setup-swatch__line setup-swatch__line--short"></span></span>
                        <span class="choice-card__title"><?= ViewEscape::escape($theme['label']) ?></span>
                        <span class="choice-card__desc"><?= ViewEscape::escape($theme['desc']) ?></span>
                    </span>
                </label>
            <?php endforeach; ?>
        </div>
        <p class="setup-section__desc">The theme applies to all of Tabularr as soon as you pick it. You can also change it later on <?= AppLink::html(SettingsDestination::General, section: 'appearance') ?>.</p>
    </fieldset>
</form>
