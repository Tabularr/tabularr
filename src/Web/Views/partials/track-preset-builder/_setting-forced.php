<?php

declare(strict_types=1);

use App\Core\Utils\ListWords;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Forced Flag: subtitles only. From Title reads the words TrackRoleDetector matches.
 *
 * @var string $kind
 * @var array<string, array<string, mixed>> $type
 * @var array<string, list<string>> $warnings TrackPresetWarnings, by place
 */

/** @var array{mode: string} $forced */
$forced = $type['forced'];
$forcedLabelId = "tpb-$kind-forced-label";
$forcedWords = [...TrackRoleDetector::FORCED_WORDS, ...TrackRoleDetector::SIGNS_WORDS, ...array_diff(TrackRoleDetector::FORCED_SONG_WORDS, ['S & S'])];
?>
<div class="modal-form-row tpb-setting" data-setting="forced" data-checked="<?= ViewEscape::escape($forced['mode']) ?>">
    <div class="modal-form-key">
        <span class="modal-form-label" id="<?= ViewEscape::escape($forcedLabelId) ?>">Forced Flag</span>
        <p class="modal-form-desc">A player shows a forced subtitle even when subtitles are off.</p>
    </div>
    <div class="modal-form-control">
        <?php
        $modesName = "{$kind}[forced][mode]";
        $modesValue = $forced['mode'];
        $modesOptions = ['leave' => 'Leave as Is', 'from_title' => 'From Title', 'clear' => 'Clear'];
        $modesLabelId = $forcedLabelId;
        $modesClass = 'tpb-mode-radio';
        $modesSmall = false;
        require __DIR__ . '/_modes.php';
        ?>
        <span class="field-help tpb-when" data-when="leave">Each subtitle keeps its flag, even one whose title marks it forced. <?= OptionName::html('Order') ?>, <?= OptionName::html('Default Track') ?>, and <?= OptionName::html('Track Names') ?> still treat that subtitle as forced.</span>
        <span class="field-help tpb-when" data-when="from_title">A subtitle whose title has the word <?= ViewEscape::escape(ListWords::joined($forcedWords, 'or')) ?> gets the flag, unless the title also names dialogue or a full track.</span>
        <span class="field-help tpb-when" data-when="clear">Every subtitle loses the forced flag.</span>
        <?php
        $warningsKey = 'text-forced';
        require __DIR__ . '/_warnings.php';
        ?>
    </div>
</div>
