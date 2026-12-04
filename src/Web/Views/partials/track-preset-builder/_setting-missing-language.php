<?php

declare(strict_types=1);
use App\Web\Presenters\ViewEscape;

/**
 * Missing Languages: the language a track tagged und or with no language gets.
 *
 * @var string $kind
 * @var array<string, array<string, mixed>> $type
 * @var array<string, string> $languageNames
 */

/** @var array{mode: string, language: string} $missing */
$missing = $type['missing_language'];
$missingLabelId = "tpb-$kind-missing-label";
?>
<div class="modal-form-row tpb-setting" data-setting="missing_language" data-checked="<?= ViewEscape::escape($missing['mode']) ?>">
    <div class="modal-form-key">
        <span class="modal-form-label" id="<?= ViewEscape::escape($missingLabelId) ?>">Missing Languages</span>
        <p class="modal-form-desc">Tracks tagged und or with no language get this language.</p>
    </div>
    <div class="modal-form-control">
        <?php
        $modesName = "{$kind}[missing_language][mode]";
        $modesValue = $missing['mode'];
        $modesOptions = ['leave' => 'Leave as Is', 'original_language' => 'Original Language', 'language' => 'A Language'];
        $modesLabelId = $missingLabelId;
        $modesClass = 'tpb-mode-radio';
        $modesSmall = false;
        require __DIR__ . '/_modes.php';
        ?>
        <div class="tpb-mode-panel tpb-when" data-when="language">
            <?php
            $selectName = "{$kind}[missing_language][language]";
            $selectValue = $missing['language'];
            $selectLabel = 'Language for tracks with none';
            require __DIR__ . '/_language-select.php';
            ?>
        </div>
        <span class="field-help tpb-when" data-when="original_language">A title with no known original language keeps these tracks as they are.</span>
    </div>
</div>
