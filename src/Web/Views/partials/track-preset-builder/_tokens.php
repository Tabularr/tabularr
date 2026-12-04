<?php

declare(strict_types=1);

use App\Tasks\TrackEdit\StreamKind;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetFormMapper;
use App\Web\Services\TrackEditor\TrackPresetSuggestions;

/**
 * A list of languages or formats as a token field.
 *
 * app/track-preset-tokens builds the field from `data-tpb-tokens`, which holds its options as
 * JSON. The field's hidden input posts the list comma-joined, and each change posts the form.
 * A ranked list's tokens show their rank and move by dragging or by Alt and an arrow key.
 * An Order list also offers Undetermined, which ranks the tracks with no language.
 * `labels` names each format of the list, so a format the library lacks keeps its name.
 *
 * @var string $kind
 * @var StreamKind $streamKind
 * @var string $listName
 * @var list<string> $listValues
 * @var string $listTarget
 * @var string $listLabel
 * @var 'language'|'format' $listType
 * @var bool $listAllowOriginal
 * @var bool $listAllowNoLanguage
 * @var bool $listRanked
 */

$isLanguage = $listType === 'language';
$listLabels = [];
if (!$isLanguage) {
    foreach ($listValues as $listValue) {
        $listLabels[$listValue] = TrackPresetSuggestions::formatLabel($streamKind, $listValue);
    }
}
$listOptions = ViewEscape::jsonAttribute([
    'type'          => $listType,
    'kind'          => $kind,
    'name'          => $listName,
    'values'        => $listValues,
    'label'         => ($isLanguage ? 'Add a language to ' : 'Add a format to ') . lcfirst($listLabel),
    'placeholder'   => $isLanguage ? 'Add a language…' : 'Add a format…',
    'allowOriginal' => (bool) ($listAllowOriginal ?? false),
    'allowNoLanguage' => (bool) ($listAllowNoLanguage ?? false),
    'ranked'        => (bool) ($listRanked ?? false),
    'maxValues'     => TrackPresetFormMapper::MAX_VALUES,
    'labels'        => (object) $listLabels,
]);
?>
<div class="token-field tpb-tokens" id="tpb-<?= ViewEscape::escape(str_replace('.', '-', $listTarget)) ?>" role="group" aria-label="<?= ViewEscape::escape($listLabel) ?>"
     data-tpb-tokens="<?= $listOptions ?>"></div>
