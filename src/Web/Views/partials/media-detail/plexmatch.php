<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * What the app's `.plexmatch` of a series tells Plex, over the orders on the Order tab.
 *
 * @var int $titleId
 * @var PlexmatchRecord $record
 * @var list<string> $missing The files that would get a line now and have none.
 * @var string $notice What the last command did, '' when none ran.
 * @var bool $failed Whether it failed.
 * @var DateFormatter|null $dateFormatter
 */

$dateFormatter = $dateFormatter ?? null;

$count = count($record->lines);
$written = $record->state === PlexmatchState::Written;
$since = $dateFormatter?->dateAndTime($record->writtenAt)['date'] ?? '';
$sentence = $written
    ? 'Tabularr\'s .plexmatch tells Plex the TMDB number of ' . CountFormatter::withNoun($count, 'file', 'files') . '.'
    : 'Tabularr\'s .plexmatch is empty and waits until Plex has read that.';
$gap = CountFormatter::withNoun(count($missing), 'file has', 'files have') . ' no line yet, because ' . (count($missing) === 1 ? 'it is' : 'they are') . ' new or renamed' . ($since === '' ? '' : ' since ' . $since) . '.';
?>
<div class="eo-block" id="plexmatch-<?= (int) $titleId ?>">
    <div class="eo-wrong">
        <?= InlineStatus::html($sentence, StatusTone::Neutral) ?>
        <button type="button" class="btn btn--link" hx-post="/ui/title/<?= (int) $titleId ?>/plexmatch/remove" hx-target="closest .eo-block" hx-swap="outerHTML"
                hx-confirm="<?= ViewEscape::escape('The file is emptied, Plex scans the series, and the file is then deleted. Watch history is saved first and put back after.') ?>"
                data-confirm-title="Remove .plexmatch File" data-confirm-ok="Remove" data-confirm-variant="warning"
                data-confirm-detail="<?= ViewEscape::escape('Plex shows ' . CountFormatter::withNoun($count, 'file', 'files') . ' by their own numbers again.') ?>">Remove</button>
    </div>
    <?php if ($missing !== []): ?>
        <div class="eo-wrong">
            <?= InlineStatus::html($gap, StatusTone::Warning) ?>
            <button type="button" class="btn btn--link" hx-post="/ui/title/<?= (int) $titleId ?>/plexmatch/write" hx-target="closest .eo-block" hx-swap="outerHTML">Write Again</button>
        </div>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
        <?= InlineStatus::html($notice, $failed ? StatusTone::Error : StatusTone::Success, small: true, attributes: ['role' => 'status']) ?>
    <?php endif; ?>
    <?php if ($written): ?>
        <details class="reference-disclosure">
            <summary>Show Files</summary>
            <pre class="eo-file"><?= ViewEscape::escape(PlexmatchText::of($record->lines)) ?></pre>
        </details>
    <?php endif; ?>
</div>
