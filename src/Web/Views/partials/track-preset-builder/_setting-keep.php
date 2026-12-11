<?php

declare(strict_types=1);

use App\Core\Utils\ListWords;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * Tracks to Keep: the languages that stay, the extra removals, and If None Match.
 *
 * The hovers are on the three whose label hides a rule the reader cannot guess, and their
 * text is built from the rules TrackRoleDetector applies.
 *
 * @var string $kind
 * @var StreamKind $streamKind
 * @var array<string, array<string, mixed>> $type
 * @var string $trackNoun
 * @var callable(array<string, string>): string $editAttributesHtml The htmx attributes of a structural edit, escaped by _section.php.
 * @var callable(string): string $autofocus
 */

/** @var array{mode: string, languages: list<string>, remove_commentary: bool, remove_sdh: bool, keep_forced: bool, remove_no_language: bool, one_per_language: bool, if_none_match: string} $keep */
$keep = $type['keep'];
$keepLabelId = "tpb-$kind-keep-label";
$isAudio = $streamKind === StreamKind::Audio;
$sdhWords = TrackRoleDetector::SDH_WORDS;
$extraTip = $isAudio
    ? 'Keeps the first main, commentary, and audio description track of each language after Order.'
    : 'Keeps the first full, signs, songs, forced, SDH, and commentary track of each language after Order.';
$checks = $isAudio
    ? [
        'remove_commentary' => [TrackPresetLabels::KEEP_OPTIONS['remove_commentary'], 'A commentary track has ' . TrackRoleDetector::COMMENTARY_TEXT . ' in its title or carries the commentary flag.'],
        'remove_no_language' => [TrackPresetLabels::KEEP_OPTIONS['remove_no_language'], ''],
        'one_per_language' => [TrackPresetLabels::KEEP_OPTIONS['one_per_language'], $extraTip],
    ]
    : [
        'keep_forced' => [TrackPresetLabels::KEEP_OPTIONS['keep_forced'], ''],
        'remove_sdh' => [TrackPresetLabels::KEEP_OPTIONS['remove_sdh'], 'An SDH track has ' . ListWords::joined($sdhWords, 'or') . ' in its title or carries the Hearing Impaired (SDH) flag.'],
        'remove_no_language' => [TrackPresetLabels::KEEP_OPTIONS['remove_no_language'], ''],
        'one_per_language' => [TrackPresetLabels::KEEP_OPTIONS['one_per_language'], $extraTip],
    ];
$ifNoneOptions = $isAudio
    ? array_diff_key(TrackPresetLabels::IF_NONE_MATCH, ['remove' => true])
    : TrackPresetLabels::IF_NONE_MATCH;
?>
<div class="modal-form-row tpb-setting" data-setting="keep" data-checked="<?= ViewEscape::escape($keep['mode']) ?>">
    <div class="modal-form-key">
        <span class="modal-form-label" id="<?= ViewEscape::escape($keepLabelId) ?>">Tracks to Keep</span>
        <p class="modal-form-desc"><?= ViewEscape::escape(ucfirst($trackNoun)) ?>s this does not keep are removed from the file.</p>
    </div>
    <div class="modal-form-control">
        <?php
        $modesName = "{$kind}[keep][mode]";
        $modesValue = $keep['mode'];
        $modesOptions = ['leave' => 'Leave as Is', 'only' => 'Only These Languages', 'except' => 'All Except These'] + ($isAudio ? [] : ['none' => 'None']);
        $modesLabelId = $keepLabelId;
        $modesClass = 'tpb-mode-radio';
        $modesSmall = false;
        require __DIR__ . '/_modes.php';
        ?>
        <div class="tpb-mode-panel tpb-when" data-when="only except">
            <?php
            $listName = "{$kind}[keep][languages]";
            $listValues = $keep['languages'];
            $listTarget = "$kind.keep.languages";
            $listLabel = 'Languages to keep';
            $listType = 'language';
            $listAllowOriginal = true;
            $listAllowNoLanguage = false;
            $listRanked = false;
            require __DIR__ . '/_tokens.php';
            ?>
            <div class="tpb-checks">
                <?php foreach ($checks as $checkKey => [$checkLabel, $checkTip]): ?>
                    <label class="tpb-check"<?= $checkTip === '' ? '' : ' data-tooltip="' . ViewEscape::escape($checkTip) . '"' ?>>
                        <input type="checkbox" id="tpb-<?= ViewEscape::escape($kind) ?>-keep-<?= ViewEscape::escape(str_replace('_', '-', $checkKey)) ?>" name="<?= ViewEscape::escape($kind) ?>[keep][<?= ViewEscape::escape($checkKey) ?>]" value="1"<?= $keep[$checkKey] ? ' checked' : '' ?>>
                        <?= ViewEscape::escape($checkLabel) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="tpb-subrow" data-checked="<?= ViewEscape::escape($keep['if_none_match']) ?>">
                <span class="tpb-subrow-label" id="tpb-<?= ViewEscape::escape($kind) ?>-if-none-label">If None Match</span>
                <?php
                $modesName = "{$kind}[keep][if_none_match]";
                $modesValue = $keep['if_none_match'];
                $modesOptions = $ifNoneOptions;
                $modesLabelId = "tpb-$kind-if-none-label";
                $modesClass = 'tpb-choice-radio';
                $modesSmall = true;
                require __DIR__ . '/_modes.php';
                ?>
                <span class="field-help tpb-choice-hint" data-when="keep_all">A file keeps every <?= ViewEscape::escape($trackNoun) ?>, and the other settings still apply. A file that would keep only commentary counts as none.</span>
                <span class="field-help tpb-choice-hint" data-when="skip_file">Nothing in the file changes, and the run lists it as skipped. A file that would keep only commentary counts as none.</span>
                <span class="field-help tpb-choice-hint" data-when="remove">Every subtitle is removed from the file. A commentary that matches stays.</span>
            </div>
        </div>
        <span class="field-help tpb-when" data-when="none">Every subtitle is removed from the file.</span>
    </div>
</div>
