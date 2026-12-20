<?php

declare(strict_types=1);

use App\Tasks\TrackEdit\Recipe\V2\DefaultSetting;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Default track: which track of the type a player starts with. No mode picks a forced
 * subtitle, so Track Number passes a forced subtitle's turn to the next one.
 *
 * @var string $kind
 * @var StreamKind $streamKind
 * @var array<string, array<string, mixed>> $type
 * @var string $trackNoun
 * @var array<string, string> $languageNames
 */

/** @var array{mode: string, language: string, position: string} $default */
$default = $type['default'];
$defaultLabelId = "tpb-$kind-default-label";
$defaultDescription = match ($streamKind) {
    StreamKind::Audio => 'The default track is the one a player starts with.',
    StreamKind::Text => 'The default subtitle is the one a player turns on by itself.',
    StreamKind::Video => 'The default video track is the one a player shows.',
};
$defaultOptions = match ($streamKind) {
    StreamKind::Audio => ['leave' => 'Leave as Is', 'position' => 'Track Number', 'original_language' => 'Original Language', 'language' => 'A Language', 'none' => 'None'],
    StreamKind::Text => ['leave' => 'Leave as Is', 'position' => 'Track Number', 'language' => 'A Language', 'none' => 'None'],
    StreamKind::Video => ['leave' => 'Leave as Is', 'position' => 'Track Number'],
};
?>
<div class="modal-form-row tpb-setting" data-setting="default" data-checked="<?= ViewEscape::escape($default['mode']) ?>">
    <div class="modal-form-key">
        <span class="modal-form-label" id="<?= ViewEscape::escape($defaultLabelId) ?>">Default Track</span>
        <p class="modal-form-desc"><?= OptionName::marked($defaultDescription) ?></p>
    </div>
    <div class="modal-form-control">
        <?php
        $modesName = "{$kind}[default][mode]";
        $modesValue = $default['mode'];
        $modesOptions = $defaultOptions;
        $modesLabelId = $defaultLabelId;
        $modesClass = 'tpb-mode-radio';
        $modesSmall = false;
        require __DIR__ . '/_modes.php';
        ?>
        <div class="tpb-mode-panel tpb-when" data-when="position">
            <input type="number" id="tpb-<?= ViewEscape::escape($kind) ?>-default-position" class="control control--sm tpb-number-input"
                   name="<?= ViewEscape::escape("{$kind}[default][position]") ?>" value="<?= ViewEscape::escape($default['position']) ?>"
                   min="1" max="<?= DefaultSetting::MAX_POSITION ?>" step="1" required aria-label="Default track number">
        </div>
        <?php if (isset($defaultOptions['language'])): ?>
            <div class="tpb-mode-panel tpb-when" data-when="language">
                <?php
                $selectName = "{$kind}[default][language]";
                $selectValue = $default['language'];
                $selectLabel = 'Default track language';
                require __DIR__ . '/_language-select.php';
                ?>
            </div>
        <?php endif; ?>
        <span class="field-help tpb-when" data-when="position">The <?= ViewEscape::escape($trackNoun) ?> at this number<?= $streamKind === StreamKind::Video ? '' : ' after Order' ?> becomes the default, counting from 1, and every other <?= ViewEscape::escape($trackNoun) ?> loses it.<?= $streamKind === StreamKind::Text ? ' A forced subtitle passes it to the next one.' : '' ?> A file with fewer tracks gets no default <?= ViewEscape::escape($trackNoun) ?>.</span>
        <span class="field-help tpb-when" data-when="original_language">The first <?= ViewEscape::escape($trackNoun) ?> in the title's original language becomes the default. A title with no known original language keeps its default.</span>
        <span class="field-help tpb-when" data-when="language">The first <?= ViewEscape::escape($trackNoun) ?> in this language<?= $streamKind === StreamKind::Text ? ' that is not forced' : '' ?>, after <?= OptionName::html('Order') ?>, becomes the default. A file with none gets no default <?= ViewEscape::escape($trackNoun) ?>.</span>
    </div>
</div>
