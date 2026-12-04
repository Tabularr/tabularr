<?php

declare(strict_types=1);

use App\Core\Utils\ListWords;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * SDH Flag: subtitles only. It sets the hearing impaired flag, and From Title reads the words
 * TrackRoleDetector matches.
 *
 * @var string $kind
 * @var array<string, array<string, mixed>> $type
 */

/** @var array{mode: string} $sdh */
$sdh = $type['sdh'];
$sdhLabelId = "tpb-$kind-sdh-label";
$sdhWords = TrackRoleDetector::SDH_WORDS;
?>
<div class="modal-form-row tpb-setting" data-setting="sdh" data-checked="<?= ViewEscape::escape($sdh['mode']) ?>">
    <div class="modal-form-key">
        <span class="modal-form-label" id="<?= ViewEscape::escape($sdhLabelId) ?>">SDH Flag</span>
        <p class="modal-form-desc">A player offers an SDH subtitle to viewers who are deaf or hard of hearing.</p>
    </div>
    <div class="modal-form-control">
        <?php
        $modesName = "{$kind}[sdh][mode]";
        $modesValue = $sdh['mode'];
        $modesOptions = ['leave' => 'Leave as Is', 'from_title' => 'From Title', 'clear' => 'Clear'];
        $modesLabelId = $sdhLabelId;
        $modesClass = 'tpb-mode-radio';
        $modesSmall = false;
        require __DIR__ . '/_modes.php';
        ?>
        <span class="field-help tpb-when" data-when="leave">Each subtitle keeps its flag, even one whose title marks it SDH. <?= OptionName::html('Tracks to Keep') ?>, <?= OptionName::html('Order') ?>, and <?= OptionName::html('Track Names') ?> still treat that subtitle as SDH.</span>
        <span class="field-help tpb-when" data-when="from_title">A subtitle whose title has the word <?= ViewEscape::escape(ListWords::joined($sdhWords, 'or')) ?> gets the flag.</span>
        <span class="field-help tpb-when" data-when="clear">Every subtitle loses the SDH flag.</span>
    </div>
</div>
