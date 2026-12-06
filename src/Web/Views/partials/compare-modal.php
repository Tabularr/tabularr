<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MediaInfoCompare\CompareSource;
use App\Web\Presenters\MediaInfoCompare\MediaInfoCompare;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The compare dialog: two versions of one file and what changed between them, read only.
 *
 * Returned by `GET /partials/files/{beforeId}/compare/{afterId}` and
 * `GET /partials/staged/{id}/compare` into the anchor of the view that opened it, and taken
 * off the page when it closes. The head names each version, its state and the task that made
 * the After. A subtitle's diff is `_subtitle-compare.php` and a video or audio file's is
 * `_mediainfo-compare.php`, where a split names one After per part and shows the part picked.
 * A Before read from its snapshot says so in a callout, since only its curated fields are kept.
 *
 * @var array{before: array<string, mixed>|null, after: array<string, mixed>|null, task: string, diff: CueDiff|null, mediainfo?: MediaInfoCompare|null, parts?: list<array<string, mixed>>, part?: int, before_source?: string, snapshot_taken?: string, snapshot_until?: string, snapshot_days?: int, error: string, key: string} $compare
 */

$mediaInfo = $compare['mediainfo'] ?? null;
$snapshot = $mediaInfo !== null && $mediaInfo->source === CompareSource::Snapshot;
$open = $compare['part'] ?? 0;

/**
 * One side of the head: its label and version, the file's name and what is known of it.
 *
 * @param array<string, mixed> $row
 * @return array{label: string, version: string, name: string, meta: list<string>}
 */
$sideOf = static function (string $label, array $row, string $task, bool $snapshot, string $keptUntil): array {
    $live = (bool) ($row['is_live'] ?? false);
    $version = Cast::toInt($row['version_number'] ?? 0);
    $state = Cast::toString($row['state_label'] ?? '');
    if ($state === '') {
        $state = $live ? 'Current file' : ($snapshot ? 'No longer in trash' : 'In trash');
    }

    return [
        'label' => $label,
        'version' => $version > 0 ? 'v' . number_format($version) : '',
        'name' => Cast::toString($row['filename'] ?? ''),
        'meta' => array_values(array_filter([
            Cast::toString($row['part_label'] ?? ''),
            $state,
            $snapshot ? ($keptUntil !== '' ? 'MediaInfo kept until ' . $keptUntil : 'MediaInfo kept') : Cast::toString($row['file_size_label'] ?? ''),
            $label === 'After' ? $task : '',
            $snapshot ? '' : Cast::toString($row['file_mtime_label'] ?? ''),
        ], static fn(string $part): bool => $part !== '' && $part !== '—')),
    ];
};

$heads = [];
if ($compare['before'] !== null) {
    $heads[] = ['part' => null, 'side' => $sideOf('Before', $compare['before'], '', $snapshot, Cast::toString($compare['snapshot_until'] ?? ''))];
}
$parts = $compare['parts'] ?? [];
if ($mediaInfo !== null && $parts !== []) {
    foreach ($parts as $index => $row) {
        $heads[] = ['part' => count($parts) > 1 ? $index : null, 'side' => $sideOf('After', $row, $compare['task'], false, '')];
    }
} elseif ($compare['after'] !== null) {
    $heads[] = ['part' => null, 'side' => $sideOf('After', $compare['after'], $compare['task'], false, '')];
}
$subtitleRow = $parts[$open] ?? $compare['after'] ?? $compare['before'] ?? [];
$subtitle = Cast::toString($subtitleRow['filename'] ?? '');
$diff = $compare['diff'];
// A Before a subtitle manager's sync kept in Tabularr's own records, with `in_trash` false, is no
// copy in the trash.
$beforeKept = ($compare['before']['is_live'] ?? true) === false && ($compare['before']['in_trash'] ?? true) !== false;
?>
<div class="modal-backdrop" id="compare-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide modal-size--tall" role="dialog" aria-modal="true" aria-labelledby="compare-modal-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?= ModalChrome::titleIcon(Icon::CompareVersions) ?>
                <?= ModalChrome::title('Compare', id: 'compare-modal-title') ?>
                <?php if ($subtitle !== ''): ?>
                    <p class="modal-header__subtitle"<?= ValueTitle::attribute($subtitle) ?>><?= ViewEscape::name($subtitle) ?></p>
                <?php endif; ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::Compare, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close compare', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <?php if ($snapshot): ?>
            <?= Callout::html(
                'The original was removed from the trash. This compare is drawn from the MediaInfo kept when it was replaced, so All fields is off.',
                CalloutTone::Info,
                Icon::StatusInfo,
                small: true,
                extra: 'compare-callout',
            ) ?>
        <?php endif; ?>
        <?php if ($heads !== []): ?>
            <div class="compare-files">
                <?php foreach ($heads as $head): ?>
                    <?php $side = $head['side']; $part = $head['part']; ?>
                    <span class="compare-files__side"<?= $part === null ? '' : ' data-compare-part="' . (int) $part . '"' . ($part === $open ? '' : ' hidden') ?>><span class="parts parts--inline"><?= LineParts::htmlOf([ViewEscape::escape($side['label']), $side['version'] === '' ? '' : Badge::html($side['version'], small: true)]) ?></span></span>
                    <span class="compare-files__name"<?= ValueTitle::attribute($side['name']) ?><?= $part === null ? '' : ' data-compare-part="' . (int) $part . '"' . ($part === $open ? '' : ' hidden') ?>><?= ViewEscape::name($side['name']) ?></span>
                    <span class="compare-files__meta"<?= $part === null ? '' : ' data-compare-part="' . (int) $part . '"' . ($part === $open ? '' : ' hidden') ?>><?php foreach ($side['meta'] as $metaPart): ?><span><?= ViewEscape::escape($metaPart) ?></span><?php endforeach; ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($diff !== null): ?>
            <?php $subtitleCompare = ['scope' => 'subtitle-compare', 'key' => $compare['key']]; ?>
            <?php include __DIR__ . '/_subtitle-compare.php'; ?>
            <p class="compare-foot">Read only.<?php if ($beforeKept): ?> The <?= OptionName::html('Before') ?> file is the copy kept in the trash, which <?= OptionName::html('File History') ?> can restore.<?php endif; ?></p>
        <?php elseif ($mediaInfo !== null): ?>
            <?php
            $mediaInfoCompare = $mediaInfo;
            $mediaInfoView = [
                'scope' => 'mediainfo-compare',
                'key' => $compare['key'],
                'open' => $open,
                'allFieldsOff' => match (true) {
                    $snapshot => 'The original is no longer in the trash, so only the fields kept when it was replaced can be shown.',
                    !$mediaInfo->hasAllFields() => 'The newer version is no longer in the trash, so only the fields kept when it was replaced can be shown.',
                    default => '',
                },
            ];
            include __DIR__ . '/_mediainfo-compare.php';
            ?>
            <p class="compare-foot">Read only. <?= ViewEscape::escape(match ($mediaInfo->source) {
                CompareSource::Snapshot => 'The Before side is the MediaInfo kept on ' . Cast::toString($compare['snapshot_taken'] ?? '') . ', when the file was replaced'
                    . (($compare['snapshot_days'] ?? 0) > 0 ? '. MediaInfo History keeps it for ' . Cast::toInt($compare['snapshot_days'] ?? 0) . ' days.' : '.'),
                CompareSource::TrashedCopy => 'The Before side is read from the copy kept in the trash, which File History can restore.',
                CompareSource::Stored => 'The Before side is the current file\'s MediaInfo, and the After side is read from the staged output.',
                CompareSource::StagedOutput => '',
            }) ?></p>
        <?php else: ?>
            <div class="modal-body">
                <?= EmptyState::html($compare['error'] !== '' ? $compare['error'] : 'These two versions cannot be compared.', icon: Icon::CompareVersions, error: true) ?>
            </div>
        <?php endif; ?>
    </div>
</div>
