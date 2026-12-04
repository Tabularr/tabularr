<?php

declare(strict_types=1);

/**
 * The size switch of step 2's video. It ends the title row of every panel that has a video,
 * so it stays in one place at every size. `app/subtitle-step-layout` marks and runs it.
 */
?>
<div class="sm-vl-size">
    <span class="sm-vl-size-label" id="sm-video-size-label">Video</span>
    <div class="segmented-control segmented-control--sm" role="group" aria-labelledby="sm-video-size-label">
        <button type="button" class="segmented-control__item" aria-pressed="false" data-action="subtitles.video-size" data-size="hidden">Hidden</button>
        <button type="button" class="segmented-control__item" aria-pressed="false" data-action="subtitles.video-size" data-size="small">Small</button>
        <button type="button" class="segmented-control__item" aria-pressed="false" data-action="subtitles.video-size" data-size="large">Large</button>
    </div>
</div>
