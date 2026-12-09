<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\ComboField;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * The file the result panel shows: a list of the files of Edit Tracks, or inside task presets
 * a library search and the file picked from it.
 *
 * The chosen file's id is a field of the settings form through its `form` attribute, so every
 * post of the form compiles the same file. A picked search hit is remembered for the next
 * opening, and the form endpoint redraws this block out of band to show it. That redraw
 * takes away the hit that had focus, so it puts focus back in the search field.
 *
 * @var bool $standalone
 * @var list<array{id: int, name: string}> $sampleFiles
 * @var array{id: int, name: string}|null $sampleFile
 * @var bool $resultOob
 */

$sampleFiles = $sampleFiles ?? [];
$sampleFile = $sampleFile ?? null;
$sampleId = $sampleFile === null ? 0 : $sampleFile['id'];
$formEndpoint = '/partials/ctx-dialog/edit-tracks/preset-builder/form';
?>
<div class="tpb-result-file" id="tpb-result-file"<?= ($resultOob ?? false) ? ' hx-swap-oob="true"' : '' ?>>
    <?php if (!($standalone ?? false)): ?>
        <?= ComboField::html(
            array_map(static fn(array $file): array => ['value' => (string) $file['id'], 'label' => $file['name']], $sampleFiles),
            (string) $sampleId,
            ['name' => '_sample_file_id', 'form' => 'track-preset-form', 'ariaLabel' => 'File', 'className' => 'combobox--sm', 'searchable' => true, 'searchAbove' => 10, 'searchPlaceholder' => 'Search files'],
            ['id' => 'tpb-sample-file', 'class' => 'tpb-sample-select', 'hx-post' => $formEndpoint, 'hx-trigger' => 'change', 'hx-include' => '#track-preset-form', 'hx-swap' => 'none', 'hx-sync' => '#track-preset-form:queue all'],
        ) ?>
        <span class="field-help"><?= ViewEscape::escape(count($sampleFiles) === 1 ? 'The file in Edit Tracks' : CountFormatter::format(count($sampleFiles)) . ' files in Edit Tracks') ?></span>
    <?php else: ?>
        <input type="hidden" name="_sample_file_id" form="track-preset-form" value="<?= (int) $sampleId ?>">
        <?= SearchField::open(small: true, fill: true) ?>
            <input id="tpb-sample-search" class="search-field-input" type="search" name="q" placeholder="Search…"
                   aria-label="Sample file" autocomplete="off"<?= ($resultOob ?? false) ? ' autofocus' : '' ?>
                   hx-get="/partials/ctx-dialog/edit-tracks/preset-builder/sample-files" hx-trigger="input changed delay:300ms, search"
                   hx-target="#tpb-sample-hits" hx-swap="innerHTML" hx-sync="this:replace">
        <?= SearchField::close() ?>
        <div id="tpb-sample-hits" class="tpb-sample-hits"></div>
        <span class="field-help">
            <?= $sampleFile === null ? 'Search for a title or an episode to see the result on its file.' : ViewEscape::name($sampleFile['name']) . ' is the sample file.' ?>
        </span>
    <?php endif; ?>
</div>
