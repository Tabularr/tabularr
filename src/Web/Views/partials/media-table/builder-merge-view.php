<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ToggleSwitch;

/**
 * The Merge Presets view of a preset builder: the presets and their order, and the result.
 * `app/preset-merge` fills it.
 *
 * @var 'column'|'style' $builderKind
 */
$mergeId = $builderKind . '-builder-merge';
$menuName = $builderKind === 'column' ? 'Columns' : 'Styles';
?>
<div class="shared-builder-merge">
    <div class="shared-builder-templates-layout">
        <div class="shared-builder-templates-list">
            <div class="shared-builder-io-region-header">
                <strong><?= Icon::PresetMerge->html() ?> Merge Presets</strong>
            </div>
            <div id="<?= $mergeId ?>-list" class="shared-builder-templates-list-inner"></div>
            <div class="preset-merge-form">
                <label for="<?= $mergeId ?>-name">Name</label>
                <input id="<?= $mergeId ?>-name" class="control control--sm" type="text" autocomplete="off" maxlength="80"
                       data-action-input="builder.merge-name">
                <div class="preset-merge-hide">
                    <label for="<?= $mergeId ?>-hide">Hide the Originals</label>
                    <?= ToggleSwitch::html(true, [
                        'id' => $mergeId . '-hide',
                        'aria-label' => 'Hide the Originals',
                        'aria-describedby' => $mergeId . '-hide-help',
                        'data-action-change' => 'builder.merge-hide',
                    ], small: true) ?>
                </div>
                <p id="<?= $mergeId ?>-hide-help" class="field-help">Takes the merged presets off the <?= $menuName ?> menu and keeps them.</p>
            </div>
        </div>
        <div class="shared-builder-templates-preview">
            <div class="shared-builder-io-region-header">
                <div class="shared-builder-templates-details" aria-live="polite">
                    <strong>Result</strong>
                    <p id="<?= $mergeId ?>-description"></p>
                </div>
            </div>
            <div class="preset-merge-note">
                <?= Callout::open(CalloutTone::Info, small: true, attributes: ['id' => $mergeId . '-note', 'role' => 'status', 'hidden' => true]) ?><?= Callout::close() ?>
            </div>
            <?php // The scroller and the inert preview are separate elements, as in the Templates view.?>
            <div class="shared-builder-templates-preview-rows">
                <div id="<?= $mergeId ?>-empty" hidden></div>
                <div id="<?= $mergeId ?>-rows"
                     class="<?= $builderKind ?>-builder-rows shared-builder-templates-preview-inner"
                     inert aria-label="Merged preset (read-only)"></div>
            </div>
        </div>
    </div>
</div>
