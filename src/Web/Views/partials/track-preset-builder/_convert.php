<?php

declare(strict_types=1);

use App\Tasks\TrackEdit\TrackEditConversion;
use App\Web\Config\Icon;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * Advanced, below the settings of whichever track type is open: the one option of Edit Tracks a
 * preset holds beside its recipe, because a schedule and a trigger take their options from their
 * presets. It is for the whole preset, so it stands under every track type. The hidden field posts
 * the option while the switch is off.
 *
 * @var bool $convertsToMkv
 */
?>
<div class="tpb-whole-preset">
    <details class="option-fold"<?= ($convertsToMkv ?? false) ? ' open' : '' ?>>
        <summary class="option-fold-summary">
            <?= Icon::ExpandRow->html('option-fold-chevron') ?>
            <span class="option-fold-title">Advanced</span>
            <span class="option-fold-meta">1 option</span>
        </summary>
        <div class="option-fold-body">
            <div class="modal-form-grid modal-form-grid--described tpb-settings">
                <div class="modal-form-row modal-form-row--full modal-form-row--check modal-form-row--switch tpb-setting">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="tpb-convert-to-mkv"><?= ViewEscape::escape(TrackEditConversion::LABEL) ?></label>
                        <p class="modal-form-desc">When a schedule, a trigger, or Run Task uses this preset, a video that cannot hold its edit, such as an AVI, a MOV, or a WebM, is converted to MKV with the edits of this whole preset. A video with no edit is not converted. A run with several presets converts when one of them has this on.</p>
                    </div>
                    <div class="modal-form-control">
                        <?= ToggleSwitch::html(
                            $convertsToMkv ?? false,
                            ['id' => 'tpb-convert-to-mkv', 'name' => TrackEditConversion::OPTION, 'value' => '1'],
                            small: true,
                            hidden: ['name' => TrackEditConversion::OPTION, 'value' => '0'],
                        ) ?>
                    </div>
                </div>
            </div>
        </div>
    </details>
</div>
