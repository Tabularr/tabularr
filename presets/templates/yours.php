<?php

declare(strict_types=1);

use PresetSite\SubmitPages;
use PresetSite\View\YourPresetsView;
use Site\View\Html;

/**
 * A person's own presets.
 *
 * @var YourPresetsView $view
 */
$presets = $view->presets();
?>
<div class="wrap ps-narrow ps-account">
    <h1>Your presets</h1>
<?php if ($presets === []): ?>
    <p>You have sent none.</p>
<?php else: ?>
    <ul class="ps-yours">
<?php foreach ($presets as ['version' => $preset, 'states' => $states, 'less' => $less]): ?>
        <li>
            <span class="ps-type ps-type--<?= Html::e($preset->kind->cssName()) ?>"><?= Html::e($preset->kind->label()) ?></span>
            <a href="<?= Html::e($preset->url()) ?>"><?= Html::e($preset->name) ?></a>
            <span class="ps-state"><?= Html::e($states) ?></span>
<?php if ($less !== ''): ?>
            <span class="ps-less"><?= Html::e($less) ?></span>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
    <div class="ps-row"><a class="btn primary" href="<?= Html::e(SubmitPages::SUBMIT) ?>">Submit a preset</a></div>
</div>
