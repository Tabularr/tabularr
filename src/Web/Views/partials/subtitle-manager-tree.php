<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\HiddenLine;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SubtitleManager\SubtitleTree;
use App\Web\Services\SubtitleManager\SubtitleTreePresenter;
use App\Web\Services\SubtitleManager\SubtitleViewState;

/**
 * The Edit Subtitles tree region: its filter bar, its notes and its rows.
 *
 * The filters work in the page, so a filter change never refetches this region. They render
 * here in their remembered state, and `subtitle-filters.js` applies them when the region
 * mounts, with the window's own state over them on a refresh. `data-opened` lists the rows
 * of the subtitle files the modal was opened on. `GET /partials/subtitles/tree` returns this
 * region alone to refresh it, with the header's count swapped out of band.
 *
 * @var SubtitleTree $tree
 * @var array{external: bool, embedded: bool, image_based: bool, preview_collapsed: bool, auto_scroll: bool, language: string, columns: list<string>, video_size: string, cover_video_size: string} $viewState
 * @var bool $outOfBand
 * @var string $iconHtml A kind filter's icon, from `Icon::html()` or a fixed glyph.
 */

/** @var SubtitleTree $tree */
/** @var array{external: bool, embedded: bool, image_based: bool, preview_collapsed: bool, auto_scroll: bool, language: string, columns: list<string>, video_size: string, cover_video_size: string} $viewState */
$outOfBand = (bool) ($outOfBand ?? false);

$languageOptions = [
    ['value' => '', 'label' => 'All Languages'],
    ['value' => SubtitleTreePresenter::NO_LANGUAGE, 'label' => 'No Language'],
];
foreach ($tree->languages as $code => $name) {
    if ($code === SubtitleTreePresenter::NO_LANGUAGE) {
        continue;
    }
    $languageOptions[] = ['value' => (string) $code, 'label' => $name];
}
$language = $viewState['language'] === SubtitleTreePresenter::NO_LANGUAGE || isset($tree->languages[$viewState['language']]) ? $viewState['language'] : '';
$languageCombo = ViewEscape::jsonAttribute(['name' => 'language', 'options' => $languageOptions, 'value' => $language, 'className' => 'sm-language-combo', 'ariaLabel' => 'Language']);

$columnLabels = ['language' => 'Language', 'flags' => 'Flags', 'format' => 'Format', 'cues' => 'Cues', 'status' => 'Status'];
$hiddenColumns = array_values(array_diff(SubtitleViewState::COLUMNS, $viewState['columns']));
$treeClasses = implode(' ', array_map(static fn(string $column): string => 'sm-hide-' . $column, $hiddenColumns));
$kindToggles = [
    'external' => [FileIcon::forFile('subtitle.srt'), 'External', 'Show the subtitle files beside each video'],
    'embedded' => [Icon::SubtitleEmbedded->html(), 'Embedded', 'Show the subtitle tracks inside each video'],
    'image_based' => [Icon::SubtitleImageBased->html(), 'Image-based', 'Include the external and embedded subtitles whose cues are pictures'],
];
/** @var array<string, string> $renamedKeys The key each subtitle with unsaved edits has now, by the one the page knows. */
$renamedKeys ??= [];
$kindCounts = $tree->kindCounts();
$multiple = count($tree->videos) > 1;
?>
<?php if ($outOfBand): ?>
    <?= Badge::html($tree->summary(), attributes: ['id' => 'subtitle-manager-count', 'hx-swap-oob' => 'true']) ?>
<?php endif; ?>
<?php if ($renamedKeys !== []): ?>
    <span hidden data-renamed-keys="<?= ViewEscape::jsonAttribute($renamedKeys) ?>"></span>
<?php endif; ?>
<div class="sm-tools">
    <?= SearchField::open() ?>
        <input type="search" class="search-field-input" placeholder="Filter" aria-label="Filter files and subtitles"
               data-tooltip="Search titles, file names, languages, formats, flags, cue counts, and statuses"
               autocomplete="off" spellcheck="false" data-action-input="subtitles.filter-text">
    <?= SearchField::close() ?>
    <?php foreach ($kindToggles as $kind => [$iconHtml, $label, $title]): ?>
        <span class="sm-kind<?= $kind === 'image_based' ? ' sm-kind--pictures' : '' ?>"><?php if ($kind === 'image_based'): ?><span class="sm-muted">including</span> <?php endif; ?><button type="button" class="chip chip--sm<?= $kindCounts[$kind] === 0 ? ' chip--muted' : '' ?>" aria-pressed="<?= $viewState[$kind] ? 'true' : 'false' ?>"
                data-tooltip="<?= ViewEscape::escape($title) ?>" data-kind="<?= ViewEscape::escape($kind) ?>" data-action="subtitles.toggle-kind"><?= $iconHtml ?> <span class="sm-kind-label"><?= ViewEscape::escape($label) ?></span> <b class="chip__count"><?= ViewEscape::escape(CountFormatter::format($kindCounts[$kind])) ?></b></button></span>
    <?php endforeach; ?>
    <div class="sm-language" data-combo="<?= $languageCombo ?>" data-action-change="subtitles.language"></div>
    <?= HiddenLine::open(attributes: ['data-subtitle-hidden' => true]) ?>
        <button type="button" class="btn btn--xs btn--ghost" data-tooltip="Show every subtitle in this window and leave the saved filters as they are" data-action="subtitles.show-all">Show All</button>
    <?= HiddenLine::close() ?>
    <span class="sm-spacer"></span>
    <?php if ($multiple): ?>
        <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Expand all" aria-label="Expand all" data-action="subtitles.expand-all"><?= Icon::ExpandAll->html() ?></button>
        <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Collapse all" aria-label="Collapse all" data-action="subtitles.collapse-all"><?= Icon::CollapseAll->html() ?></button>
    <?php endif; ?>
    <span class="sm-columns">
        <button type="button" class="btn btn--xs btn--ghost" aria-haspopup="menu" aria-expanded="false" aria-label="Columns" data-tooltip="Columns" data-action="subtitles.open-columns"><?= Icon::BuilderColumns->html() ?> <span class="sm-columns-label">Columns</span></button>
        <span class="menu menu--sm menu--end sm-menu" role="menu" aria-label="Columns" hidden>
            <?php foreach ($columnLabels as $column => $label):
                $shown = in_array($column, $viewState['columns'], true);
                ?>
                <button type="button" class="menu-item" role="menuitemcheckbox" aria-checked="<?= $shown ? 'true' : 'false' ?>"
                        data-column="<?= ViewEscape::escape($column) ?>" data-action="subtitles.toggle-column">
                    <i class="<?= Icon::SelectedCheck->classes() ?> menu-item-check" aria-hidden="true"></i>
                    <span class="menu-item-label"><?= ViewEscape::escape($label) ?></span>
                </button>
            <?php endforeach; ?>
        </span>
    </span>
</div>
<?php if ($tree->truncated): ?>
    <?= Callout::open(CalloutTone::Info, small: true, extra: 'sm-note', tag: 'p') ?><span>Only the first <?= ViewEscape::escape(CountFormatter::format($tree->limit)) ?> videos are listed. To see the rest, open <?= OptionName::html('Edit Subtitles') ?> on fewer files or on a folder that holds fewer.</span><?= Callout::close('p') ?>
<?php endif; ?>
<?php if ($tree->unlistedFolders !== []): ?>
    <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['data-tooltip' => implode("\n", $tree->unlistedFolders)], extra: 'sm-note', tag: 'p') ?>
        <?= ViewEscape::escape(count($tree->unlistedFolders) === 1 ? 'One folder could not be listed, so its' : CountFormatter::format(count($tree->unlistedFolders)) . ' folders could not be listed, so their') ?> subtitle files come from the last scan and may be out of date.
    <?= Callout::close('p') ?>
<?php endif; ?>
<div class="sm-tree<?= $treeClasses !== '' ? ' ' . ViewEscape::escape($treeClasses) : '' ?>" role="tree" aria-label="Subtitles" aria-multiselectable="true"
     data-subtitle-tree
     data-language="<?= ViewEscape::escape($language) ?>"
     <?php if ($tree->openedIds !== []): ?>data-opened="<?= ViewEscape::escape(implode(' ', $tree->openedIds)) ?>"<?php endif; ?>
     data-on-mount="subtitles.mount-tree">
    <div class="list-head list-head--sm sm-tree-head">
        <label class="checkbox-hit-area"><input type="checkbox" class="sm-check" aria-label="Select all shown subtitles" data-action-change="subtitles.check-all"><span class="checkbox-hit-area__ring"></span></label><span></span><span>Name</span>
        <span data-col="language">Language</span>
        <span data-col="flags" data-tooltip="Hearing Impaired (SDH) is read from the track's flag or title, or from the file's name.">Flags</span>
        <span data-col="format">Format</span>
        <span data-col="cues" class="sm-num">Cues</span>
        <span data-col="status" class="sm-num">Status</span>
    </div>
    <?php foreach ($tree->videos as $video): ?>
        <?php include __DIR__ . '/_subtitle-manager-video.php'; ?>
    <?php endforeach; ?>
    <?php if ($tree->videos === []): ?>
        <?= EmptyState::open(small: true, tag: 'p') ?>None of these files is a video in the library.<?= EmptyState::close('p') ?>
    <?php endif; ?>
    <?= EmptyState::open(small: true, attributes: ['data-subtitle-filter-empty' => true, 'hidden' => true], tag: 'p') ?>No file matches the search.<?= EmptyState::close('p') ?>
    <?php if ($tree->unmatched !== []): ?>
        <div class="sm-unmatched">
            <div class="sm-unmatched-head">
                <?= Icon::SubtitleUnmatched->html() ?>
                <?= ViewEscape::escape(count($tree->unmatched) === 1 ? 'One subtitle file matches no video.' : CountFormatter::format(count($tree->unmatched)) . ' subtitle files match no video.') ?>
            </div>
            <?php foreach ($tree->unmatched as $file): ?>
                <div class="sm-unmatched-row<?= $file['opened'] ? ' is-opened' : '' ?>">
                    <?= FileIcon::forFile($file['fileName']) ?>
                    <span class="sm-unmatched-name"><?= ViewEscape::name($file['fileName']) ?></span>
                    <span class="sm-muted"><?= OptionName::marked($file['reason']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
