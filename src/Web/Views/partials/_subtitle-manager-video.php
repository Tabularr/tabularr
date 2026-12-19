<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TrackFlag;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SubtitleManager\SubtitleTreePresenter;
use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use App\Web\Services\SubtitleManager\SubtitleTreeVideo;

/**
 * One video's file row in the Edit Subtitles tree, and its subtitle rows.
 *
 * The file row shows one language chip per subtitle, up to ten, and a `+N` menu for the
 * rest. A chip, its menu entry and its subtitle row share the short `data-source`, which is
 * how `subtitle-tree.js` keeps them checked together, and the row alone carries the source's
 * full `data-key`. The block lists each refusal sentence once in `data-refusals`, and a row's
 * `data-refuse` names an action and the sentence's index, as `clean:0 fix:0`. The markup is
 * kept terse because a season of 40-track files renders thousands of these rows. The Flags
 * column draws Forced, Default, SDH, and Commentary in the order and with the glyphs of
 * `TrackFlag`, as Edit Tracks does, which are the four flags New Subtitles shows too.
 *
 * @var SubtitleTreeVideo $video
 * @var string $rowsHtml The subtitle rows, built below with every value passed through `ViewEscape::escape()`.
 */

/** @var SubtitleTreeVideo $video */
$chipLimit = 10;
$languageLabel = static fn(SubtitleTreeTrack $track): string => $track->languageName !== '' ? $track->languageName : (implode(', ', $track->languageCodes) ?: 'No language');
$sdhIcon = Icon::HearingImpairedTrack->html();
$refusalTexts = [];
$refuseAttribute = static function (SubtitleTreeTrack $track) use (&$refusalTexts): string {
    $parts = [];
    foreach ($track->refusals as $action => $refusal) {
        if ($refusal === '') {
            continue;
        }
        $index = array_search($refusal, $refusalTexts, true);
        if ($index === false) {
            $refusalTexts[] = $refusal;
            $index = count($refusalTexts) - 1;
        }
        $parts[] = $action . ':' . $index;
    }

    return implode(' ', $parts);
};
// Every flag that is on lights in the teal, and Forced carries the modifier that lights it in the gold.
$flag = static fn(TrackFlag $case, bool $on, string $title, string $iconHtml): string => '<span class="sm-flag'
    . ($case === TrackFlag::Forced ? ' sm-flag--forced' : '')
    . ($on ? ' is-on" data-tooltip="' . $title . '"' : '"') . '>' . $iconHtml . '</span>';
$flagsHtml = static function (SubtitleTreeTrack $track) use ($flag): string {
    $html = '';
    foreach (TrackFlag::cases() as $case) {
        [$on, $title] = match ($case) {
            TrackFlag::Forced => [$track->forced, $case->title()],
            TrackFlag::Default => [$track->default, $case->title()],
            TrackFlag::HearingImpaired => [$track->hearingImpaired, $track->hearingImpairedSource()],
            TrackFlag::Commentary => [$track->commentary, $case->title()],
            default => [null, ''],
        };
        if ($on !== null) {
            $html .= $flag($case, $on, ViewEscape::escape($title), '<i class="fa-solid ' . ViewEscape::escape($case->glyph()) . '" aria-hidden="true"></i>');
        }
    }

    return $html;
};
$rowsHtml = '';
foreach ($video->tracks as $track) {
    $nameHtml = $track->external
        ? '<span class="sm-origin">' . FileIcon::forFile($track->fileName) . '</span><span class="sm-tn sm-tn--file" data-tooltip="Subtitle file">' . Icon::SubtitleFile->html() . '</span><span class="sm-sfx"' . ValueTitle::attribute($track->fileName) . '>' . ViewEscape::escape($track->name) . '</span>'
        : Icon::SubtitleEmbedded->html('sm-origin sm-origin--embedded')
            . '<span class="sm-tn" data-tooltip="Track number">' . ($track->trackNumber === null ? '?' : $track->trackNumber) . '</span>'
            . ($track->name !== '' ? '<span class="sm-t">' . ViewEscape::escape($track->name) . '</span>' : '<span class="sm-t is-none">No title</span>');
    $statusesHtml = '';
    foreach ($track->statuses as $status) {
        $statusesHtml .= Badge::html($status['label'], $status['kind'] === 'image' ? BadgeTone::Muted : BadgeTone::Warning, small: true, attributes: ['data-tooltip' => $status['title']]);
    }
    $rowsHtml .= '<div class="sm-row sm-row-track' . ($track->imageBased ? ' is-image' : '') . '" role="treeitem" aria-level="2" aria-checked="false" tabindex="-1"'
        . ' data-source="' . ViewEscape::escape($track->id) . '" data-key="' . ViewEscape::escape($track->key) . '"'
        . ' data-origin="' . ($track->external ? 'external' : 'embedded') . '" data-language="' . ViewEscape::escape(implode(' ', $track->languageCodes) ?: SubtitleTreePresenter::NO_LANGUAGE) . '"'
        . ' data-label="' . ViewEscape::escape(($video->code !== '' ? $video->code . ' ' : '') . $track->label()) . '"'
        . ' data-refuse="' . ViewEscape::escape($refuseAttribute($track)) . '"'
        . ($track->conversions === [] ? '' : ' data-converts="' . ViewEscape::escape(implode(' ', array_map(static fn(string $action, string $format): string => $action . ':' . $format, array_keys($track->conversions), $track->conversions))) . '"')
        . ' data-action="subtitles.focus-track">'
        . '<label class="checkbox-hit-area"><input type="checkbox" class="sm-check" tabindex="-1" aria-label="Select this subtitle" data-action-change="subtitles.check-track"><span class="checkbox-hit-area__ring"></span></label><span></span>'
        . '<span class="sm-nm">' . $nameHtml . '</span>'
        . '<span class="sm-lg" data-col="language"' . ValueTitle::attribute($track->languageCodes === [] ? '' : $languageLabel($track)) . '>' . ($track->languageCodes === [] ? '<span class="sm-muted">No language</span>' : ViewEscape::escape($languageLabel($track))) . '</span>'
        . '<span class="sm-ty" data-col="flags">' . $flagsHtml($track) . '</span>'
        . '<span class="sm-fm" data-col="format">' . ViewEscape::escape($track->formatLabel) . ($track->external ? ' <span class="sm-muted">(External)</span>' : '') . '</span>'
        . '<span class="sm-cu" data-col="cues">' . ($track->cueCount === null ? '' : CountFormatter::format($track->cueCount)) . '</span>'
        . '<span class="sm-stt" data-col="status">' . $statusesHtml . '</span></div>' . "\n";
}
$chipsHtml = '';
foreach (array_slice($video->tracks, 0, $chipLimit) as $track) {
    $chipsHtml .= '<button type="button" tabindex="-1" class="sm-lc ' . ($track->external ? 'sm-lc--external' : 'sm-lc--embedded')
        . ($track->imageBased ? ' is-image' : '') . ($track->readsAsWarning ? ' is-warn' : '') . ($track->languageCodes === [] ? ' is-unknown' : '') . '"'
        . ' data-tooltip="' . ViewEscape::escape($track->chipTitle()) . '"'
        . ' data-source="' . ViewEscape::escape($track->id) . '" data-action="subtitles.check-chip">' . ViewEscape::escape($track->chipCode())
        . ($track->forced ? Icon::ForcedTrack->html() : ($track->hearingImpaired ? $sdhIcon : '')) . '</button>';
}
$more = array_slice($video->tracks, $chipLimit);
$tracksId = 'sm-tracks-' . $video->videoId;
?>
<div class="sm-video<?= $video->open ? ' is-open' : '' ?>" data-video-block data-video-id="<?= (int) $video->videoId ?>"
     data-details="<?= $video->detailsRead ? 'read' : ($video->hasText() ? 'unread' : 'none') ?>"
     data-refusals="<?= ViewEscape::jsonAttribute($refusalTexts) ?>">
    <div class="sm-row sm-row-video" role="treeitem" aria-level="1" aria-checked="false" tabindex="-1"
         aria-expanded="<?= $video->open ? 'true' : 'false' ?>" aria-controls="<?= ViewEscape::escape($tracksId) ?>" data-video-row>
        <label class="checkbox-hit-area"><input type="checkbox" class="sm-check" tabindex="-1" aria-label="Select every subtitle of this file"
               data-action-change="subtitles.check-video"<?= $video->tracks === [] ? ' disabled' : '' ?>><span class="checkbox-hit-area__ring"></span></label>
        <button type="button" class="sm-chev" tabindex="-1" aria-label="Show its subtitles" data-action="subtitles.toggle-video"><?= Icon::ExpandRow->html() ?></button>
        <span class="sm-vn"<?= ValueTitle::attribute($video->fileName) ?>><?php if ($video->code !== ''): ?><span class="sm-ep"><?= ViewEscape::escape($video->code) ?></span><?php endif; ?><span class="sm-ttl"><?= ViewEscape::name($video->title) ?></span></span>
        <span class="sm-chips"><?= $chipsHtml ?><?php if ($more !== []): ?><span class="sm-more"><button type="button" class="sm-lc sm-lc--more" tabindex="-1" aria-haspopup="menu" aria-expanded="false"
                    data-tooltip="<?= ViewEscape::escape(CountFormatter::format(count($more))) ?> more subtitles" data-action="subtitles.open-more">+<?= ViewEscape::escape(CountFormatter::format(count($more))) ?></button><span class="menu menu--sm sm-menu" role="menu" aria-label="<?= ViewEscape::escape(CountFormatter::format(count($more))) ?> more subtitles" hidden>
                <span class="menu-heading"><?= ViewEscape::escape(CountFormatter::format(count($more))) ?> more subtitles</span>
                <?php foreach ($more as $track): ?>
                    <button type="button" class="menu-item" role="menuitemcheckbox" aria-checked="false" data-source="<?= ViewEscape::escape($track->id) ?>" data-action="subtitles.check-chip"><i class="<?= Icon::SelectedCheck->classes() ?> menu-item-check" aria-hidden="true"></i><span class="menu-item-label"><?= ViewEscape::escape($languageLabel($track) . ', ' . $track->label()) ?></span></button>
                <?php endforeach; ?>
            </span></span><?php endif; ?></span>
        <span class="sm-stt"><?= OptionName::marked($video->summary()) ?></span>
    </div>
    <div class="sm-tracks" role="group" id="<?= ViewEscape::escape($tracksId) ?>"<?= $video->open ? '' : ' hidden' ?>>
<?= $rowsHtml ?>
    </div>
</div>
