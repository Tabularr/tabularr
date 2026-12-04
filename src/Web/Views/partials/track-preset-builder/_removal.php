<?php

declare(strict_types=1);

use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * The Removes Tracks badge of the preset as the form holds it. The form endpoint swaps it out of
 * band after every change, and it is empty while nothing removes a track.
 *
 * @var bool $removesTracks
 * @var bool $removalOob
 */

$removalAttributes = ['id' => 'tpb-removal'] + (($removalOob ?? false) ? ['hx-swap-oob' => 'true'] : []);
?>
<?= ($removesTracks ?? false)
    ? Badge::html(TrackPresetLabels::REMOVES_TRACKS, BadgeTone::Warning, small: true, attributes: $removalAttributes + ['data-tooltip' => TrackPresetLabels::REMOVES_TRACKS_TIP], extra: 'tpb-removal')
    : '<span id="tpb-removal"' . (($removalOob ?? false) ? ' hx-swap-oob="true"' : '') . ' hidden></span>' ?>
