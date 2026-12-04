<?php

declare(strict_types=1);

/**
 * The result panel: what the preset as it stands in the form does to one file.
 *
 * The form endpoint swaps the body out of band after every change, so the Before and After
 * switch and the file picker keep their state.
 *
 * @var bool $standalone
 */
?>
<aside class="tpb-result" id="tpb-result" data-checked="after" aria-labelledby="tpb-result-title">
    <div class="tpb-result-head">
        <h3 class="tpb-result-title" id="tpb-result-title">Result</h3>
        <div class="segmented-control segmented-control--sm tpb-result-view" role="radiogroup" aria-label="Tracks shown">
            <input type="radio" class="segmented-control__input tpb-result-view-radio" id="tpb-result-view-before" name="tpb_result_view" value="before"><label class="segmented-control__item" for="tpb-result-view-before">Before</label>
            <input type="radio" class="segmented-control__input tpb-result-view-radio" id="tpb-result-view-after" name="tpb_result_view" value="after" checked><label class="segmented-control__item" for="tpb-result-view-after">After</label>
        </div>
    </div>
    <?php $resultOob = false; ?>
    <?php require __DIR__ . '/_result-file.php'; ?>
    <?php require __DIR__ . '/_result-body.php'; ?>
</aside>
