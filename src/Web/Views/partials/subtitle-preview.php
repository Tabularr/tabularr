<?php
declare(strict_types=1);

use App\Core\Files\FileExtension;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\DataTable;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\FileNameText;
use App\Web\Presenters\LongList;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\SubtitleCoverage;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The preview column of Edit Subtitles for one source: heading, coverage, player and cues.
 *
 * `app/subtitle-preview` mounts the player and owns the cue table's sorting, search, Follow
 * video and Timing. The rail and the body are both rendered, and `is-collapsed` picks one.
 * The split layout sets a small player and the coverage bar beside the cues, with the actions
 * over the cues, for a preview inside a list that already names the file and the track. It
 * has no heading or rail and cannot collapse.
 *
 * @param array<string, mixed>|null $preview  From SubtitlePreviewPresenter::present(), or null when the source was not found.
 * @param string                    $sourceKey  The source key the column was asked for.
 * @param bool                      $collapsed  Whether the column renders as its rail.
 * @param bool                      $split      Whether the player sits beside the cues, without a heading.
 * @param string                    $mercureUrl The subscribe URL a pending track waits on, or empty.
 * @param string|null               $cspNonce
 */
$sourceKey = Cast::toString($sourceKey ?? '');
$split = ($split ?? false) === true;
$collapsed = !$split && ($collapsed ?? false) === true;
$mercureUrl = Cast::toString($mercureUrl ?? '');
/** @var array{key: string, videoId: int, videoFileName: string, external: bool, heading: string, name: string, track: string, fileParts: list<string>, state: string, reason: string, cueCount: int, coverage: SubtitleCoverage, rangeLabel: string, rows: list<array{index: int, start: string, end: string, length: string, startMs: int, endMs: int, lines: list<string>, class: string}>, player: array{kind: string, note: string}, canShowRaw: bool, canDownload: bool, timingOnly: bool}|null $preview */
$preview = $preview ?? null;
$query = 'source=' . rawurlencode($sourceKey);
$refreshUrl = '/partials/subtitles/preview?' . $query
    . (str_starts_with($sourceKey, 'received:') && $preview !== null ? '&video_id=' . (int) $preview['videoId'] : '')
    . ($split ? '&layout=split' : '');
$fileUrl = '/ui/subtitles/source-file?' . $query;
$state = $preview['state'] ?? 'missing';
?>
<section class="subtitle-preview<?= $split ? ' subtitle-preview--split' : '' ?><?= $collapsed ? ' is-collapsed' : '' ?>"
         data-on-mount="subtitle-preview.mount"
         data-source="<?= ViewEscape::escape($sourceKey) ?>"
         data-state="<?= ViewEscape::escape($state) ?>"
         data-refresh-url="<?= ViewEscape::escape($refreshUrl) ?>"
<?php if ($preview !== null): ?>
         data-video-id="<?= (int) $preview['videoId'] ?>"
         data-player-kind="<?= ViewEscape::escape($preview['player']['kind']) ?>"
         data-player-url="<?= ViewEscape::escape($fileUrl) ?>"
<?php endif; ?>
<?php if ($mercureUrl !== ''): ?>
         data-mercure-url="<?= ViewEscape::escape($mercureUrl) ?>"
<?php endif; ?>
         aria-label="Subtitle preview">
<?php if (!$split): ?>
    <div class="sp-rail">
        <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitle-preview.expand"
                data-tooltip="Show the preview" aria-label="Show the preview"><?= Icon::ExpandColumn->html() ?></button>
        <span class="sp-rail-label">Preview</span>
    </div>
<?php endif; ?>
    <div class="sp-body">
<?php if ($preview === null): ?>
<?php if (!$split): ?>
        <div class="sp-head">
            <div class="sp-title">
                <span class="sp-spacer"></span>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitle-preview.collapse"
                        data-tooltip="Hide the preview" aria-label="Hide the preview"><?= Icon::CollapseColumn->html() ?></button>
            </div>
        </div>
<?php endif; ?>
        <?= EmptyState::line(str_starts_with($sourceKey, 'received:')
            ? 'This received file is no longer held. Drop it on Edit Subtitles again.'
            : "This subtitle is no longer in its video's folder or track list.", Icon::StatusWarning) ?>
<?php else: ?>
<?php ob_start(); ?>
                <span class="sp-actions">
                    <button type="button" class="btn btn--xs btn--ghost<?= $split ? ' btn--icon' : '' ?> sp-raw-toggle" data-action="subtitle-preview.toggle-raw"
                            data-raw-url="/partials/subtitles/preview/raw?<?= ViewEscape::escape($query) ?>" aria-pressed="false"
<?php if (!$preview['canShowRaw']): ?>
                            disabled data-tooltip="This subtitle has no text to show"
<?php else: ?>
                            data-tooltip="Show the subtitle as text"
<?php endif; ?>
                            <?= $split ? 'aria-label="Raw file"' : '' ?>><?= Icon::RawSubtitleText->html() ?><?= $split ? '' : ' Raw file' ?></button>
<?php if ($preview['canDownload']): ?>
                    <a class="btn btn--xs btn--icon btn--ghost" href="<?= ViewEscape::escape($fileUrl) ?>&amp;download=1" download
                       data-tooltip="Download" aria-label="Download"><?= Icon::Download->html() ?></a>
<?php else: ?>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" disabled
                            data-tooltip="This subtitle has no file to download" aria-label="Download"><?= Icon::Download->html() ?></button>
<?php endif; ?>
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="preview.open"
                            data-file-id="<?= (int) $preview['videoId'] ?>" data-ext="<?= ViewEscape::escape(FileExtension::of($preview['videoFileName'])) ?>"
                            data-label="<?= ViewEscape::escape($preview['videoFileName']) ?>"
                            data-tooltip="Open the video in the player" aria-label="Open the video in the player"><?= Icon::OpenInPlayer->html() ?></button>
                </span>
<?php $actions = (string) ob_get_clean(); ?>
<?php ob_start(); ?>
<?php if ($preview['rangeLabel'] !== ''): ?>
            <div class="sp-cov">
                <div class="sp-coverage" data-action="subtitle-preview.seek-coverage"
                     data-axis-ms="<?= (int) $preview['coverage']->axisMs ?>" data-tooltip="Where cues fall across the runtime. Click to play from there.">
<?php foreach ($preview['coverage']->segments as $segment): ?>
                    <b class="sp-cov--level<?= (int) $segment['level'] ?>" style="left:<?= (float) $segment['left'] ?>%;width:<?= (float) $segment['width'] ?>%"></b>
<?php endforeach; ?>
<?php if ($preview['coverage']->runtimeAt !== null): ?>
                    <span class="sp-cov-end" style="left:<?= (float) $preview['coverage']->runtimeAt ?>%" data-tooltip="The video ends here, before the last cue"></span>
<?php endif; ?>
                    <span class="sp-cov-head" hidden></span>
                </div>
                <span class="sp-range"><?= ViewEscape::escape($preview['rangeLabel']) ?></span>
            </div>
<?php endif; ?>
<?php $coverage = (string) ob_get_clean(); ?>
<?php if (!$split): ?>
        <div class="sp-head">
            <div class="sp-title">
<?php if ($preview['external']): ?>
                <span class="sp-origin"><?= FileIcon::forFile($preview['name']) ?></span>
<?php else: ?>
                <?= Icon::SubtitleEmbedded->html('sp-origin sp-origin--embedded') ?>
<?php endif; ?>
<?php if ($preview['track'] !== ''): ?>
                <span class="sm-tn sp-track" data-tooltip="Track number"><?= ViewEscape::escape($preview['track']) ?></span>
<?php endif; ?>
                <span class="sp-heading"<?= ValueTitle::attribute(trim($preview['heading'] . ' ' . $preview['name'] . ' ' . $preview['track'])) ?>>
                    <span class="sp-code"><?= ViewEscape::escape($preview['heading']) ?></span>
                    <span class="sp-name<?= $preview['external'] ? ' sp-name--suffix' : '' ?>"><?= ViewEscape::name($preview['name']) ?></span>
                </span>
                <span class="sp-spacer"></span>
<?= $actions ?>
                <button type="button" class="btn btn--xs btn--icon btn--ghost" data-action="subtitle-preview.collapse"
                        data-tooltip="Hide the preview" aria-label="Hide the preview"><?= Icon::CollapseColumn->html() ?></button>
            </div>
            <div class="sp-file"><div class="parts"><?php foreach ($preview['fileParts'] as $index => $part): ?><?= $index === 0 ? '' : ' ' ?><span><?= $index === 0 ? FileNameText::name($part) : ViewEscape::escape($part) ?></span><?php endforeach; ?></div></div>
<?= $coverage ?>
        </div>
<?php endif; ?>
        <div class="sp-player" data-player-host>
<?php if ($preview['player']['note'] !== ''): ?>
            <p class="sp-player-note"><?= Icon::StatusInfo->html() ?> <?= OptionName::marked($preview['player']['note']) ?></p>
<?php endif; ?>
        </div>
<?php if ($split): ?>
<?= $coverage ?>
<?php endif; ?>
<?php if ($state === 'ready' || $split): ?>
        <div class="sp-tools">
<?php if ($state === 'ready'): ?>
            <?= SearchField::open(small: true, fill: true) ?>
                <input type="search" class="search-field-input" placeholder="Search…" aria-label="Search the cues"
                       data-action-input="subtitle-preview.search"<?= $preview['timingOnly'] ? ' disabled' : '' ?>>
            <?= SearchField::close() ?>
            <?= ToggleSwitch::html(true, ['data-action-change' => 'subtitle-preview.follow'], 'Follow video', small: true) ?>
            <?= ToggleSwitch::html(false, ['data-action-change' => 'subtitle-preview.timing'], 'Timing', small: true) ?>
<?php endif; ?>
<?php if ($split): ?>
<?= $actions ?>
<?php endif; ?>
        </div>
<?php endif; ?>
        <div class="sp-cues-scroll" data-list-scroll>
<?php if ($state === 'ready' && $preview['cueCount'] > 0): ?>
<?php $long = count($preview['rows']) > LongList::CUE_ROWS; ?>
            <table class="data-table data-table--sm data-table--sticky data-table--top data-table--hover sp-cues">
                <thead data-list-head>
                <tr>
                    <?= DataTable::sortHead('#', 'asc', class: 'data-table__num', attributes: ['data-action' => 'subtitle-preview.sort'], cellAttributes: ['data-sort-key' => 'index'], defaultDirection: 'asc') ?>
                    <?= DataTable::sortHead('Start', null, class: 'data-table__num', attributes: ['data-action' => 'subtitle-preview.sort'], cellAttributes: ['data-sort-key' => 'start']) ?>
                    <?= DataTable::sortHead('End', null, class: 'data-table__num', attributes: ['data-action' => 'subtitle-preview.sort'], cellAttributes: ['data-sort-key' => 'end']) ?>
                    <?= DataTable::sortHead('Length', null, class: 'data-table__num', attributes: ['data-action' => 'subtitle-preview.sort'], cellAttributes: ['data-sort-key' => 'length']) ?>
                    <?= DataTable::sortHead('Text', null, attributes: ['data-action' => 'subtitle-preview.sort'], cellAttributes: ['data-sort-key' => 'text']) ?>
                </tr>
                </thead>
                <tbody<?= $long ? ' data-long-body' : '' ?>>
<?php if ($long): ?></tbody><script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="text/plain" data-long-list="<?= (int) LongList::CUE_ROWS ?>" data-text="<?= ViewEscape::escape('.sp-text') ?>" data-wide="<?= ViewEscape::escape(implode(' ', LongList::widest(array_map(static fn(array $row): array => [(string) $row['index'], $row['start'], $row['end'], $row['length'], ...LongList::longestLine($row['lines'])], $preview['rows'])))) ?>"><?php LongList::begin(); ?><?php endif; ?>
<?php foreach ($preview['rows'] as $row): ?>
<tr data-start="<?= (int) $row['startMs'] ?>" data-end="<?= (int) $row['endMs'] ?>"<?= $long ? ' data-size="' . ViewEscape::escape(LongList::size($row['lines'])) . '"' : '' ?>><td class="data-table__num"><?= (int) $row['index'] ?></td><td class="data-table__num"><?= ViewEscape::escape($row['start']) ?></td><td class="data-table__num"><?= ViewEscape::escape($row['end']) ?></td><td class="data-table__num"><?= ViewEscape::escape($row['length']) ?></td><td class="sp-text <?= ViewEscape::escape($row['class']) ?>"><?php if ($row['lines'] === []): ?><span class="sp-picture">Picture</span><?php endif; ?><?php foreach ($row['lines'] as $line): ?><span class="sp-cue-line" dir="auto"><?= ViewEscape::escape($line) ?></span><?php endforeach; ?></td></tr><?= $long ? LongList::END : '' ?>
<?php endforeach; ?>
                <?php if ($long): ?><?php LongList::end(); ?></script><?php else: ?></tbody><?php endif; ?>
            </table>
<?php elseif ($state === 'ready'): ?>
            <?= EmptyState::line('This subtitle holds no cues.') ?>
<?php elseif ($state === 'pending'): ?>
            <?= EmptyState::open(small: true, attributes: ['role' => 'status']) ?>
                <?= Spinner::html() ?>
                <span>Reading the subtitle tracks from the video. The cues appear when it finishes.</span>
                <button type="button" class="btn btn--sm" data-recheck="subtitle-preview" data-action="subtitle-preview.refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
            <?= EmptyState::close() ?>
<?php else: ?>
<?php if ($state === 'failed'): ?>
            <?= EmptyState::open(small: true) ?>
                <?= Icon::StatusWarning->html('empty-state__icon') ?><span><?= OptionName::marked($preview['reason']) ?></span>
                <button type="button" class="btn btn--sm" data-recheck="subtitle-preview" data-action="subtitle-preview.refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again</button>
            <?= EmptyState::close() ?>
<?php else: ?>
            <?= EmptyState::line($preview['reason'], Icon::StatusWarning) ?>
<?php endif; ?>
<?php endif; ?>
        </div>
        <div class="sp-raw" hidden></div>
<?php endif; ?>
    </div>
</section>
