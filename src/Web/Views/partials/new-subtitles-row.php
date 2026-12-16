<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageFlags;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AlertChip;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\FlagIcon;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitleRowText;
use App\Web\Presenters\NewSubtitlesView;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\TrackFlag;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\AutomaticIcon;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * One row of New Subtitles: its box, its video, its subtitle, its flags, where it came from and
 * when, its alerts, and its buttons.
 *
 * The group's heading names the title, so the Video cell says which of the group's videos the
 * subtitle belongs to, as {@see NewSubtitlePageRow::videoLines()} says: an episode's number over
 * its title, or a movie's edition and release. The Subtitle cell names the subtitle the way a
 * player does, by its language with its flag. Under the language a file shows the end of its name
 * after its video's name, such as .en.sdh.srt, with the button that copies its full path, and a
 * track, whose number stands before its language, shows its own title, or nothing when it has none.
 * A file and a track therefore read alike, whether or not Embedded Subtitles lists tracks.
 *
 * Every waiting row shows the same buttons in the same places: Delete and Blacklist, Review, Move
 * to Trash, and Checked, or Still Fits the Video after its video changed from outside Tabularr. A
 * button that does not apply to the row is shown off in its place, `aria-disabled` so the keyboard
 * reaches it, with a tooltip that says why, such as that no subtitle manager offers Delete and
 * Blacklist for the subtitle, or that a subtitle inside the video is removed with Edit Tracks, so
 * no row leaves a gap. Delete and Blacklist, which asks first, is there only while a subtitle
 * manager connection is turned on, and is red, as Move to Trash is, because it deletes the file
 * too. A waiting file a subtitle manager such as Bazarr reported also has Ask Bazarr to Sync
 * beside a timing alert.
 * While a request to the subtitle manager is on its way the row says that it waits for it, and
 * once a sync ended it says what the sync moved, with Compare. A file whose subtitle manager's
 * history the background has not read yet says so where the provider and the score go. An alert that a step of Edit Subtitles fixes is
 * a button that opens Edit Subtitles on that step, such as Fix for Long lines, and Review marks
 * every such step in the dialog's bar. A check against the audio of the video shows as an alert
 * marked with a wave, which opens Sync to Audio, with Sync to Audio beside a change to write. A
 * waiting row whose timing is in question offers Check Against Audio, which asks Read Audio for
 * Subtitle Checks to check it in the background, and the row says that the check waits until the
 * check lands, when the row draws again. While Check New Subtitles Against the Audio is not For
 * Every New Subtitle, such a row whose timing looks off also links to that setting. An ignored row has Review and Stop Ignoring,
 * and a checked row, crossed out, has Review alone. A row just ignored, which the Waiting list
 * draws in its place after Ignore in Edit Subtitles or in another tab, is crossed out as a
 * checked row is and wears the Ignored badge where a checked row wears Checked. Review opens Edit Subtitles on the subtitle,
 * checked and previewed, with the strip that says why it waits. Every cell starts at the row's
 * top, and below 960 pixels the subtitle, the flags, and the source fold into a second line,
 * which `.ns-facts` wraps.
 *
 * @param NewSubtitlePageRow $pageRow
 * @param DateFormatter|null $dateFormatter The per-request template global.
 * @param bool               $oob           Whether the row replaces itself out of band, as a mark answers.
 */

/** @var NewSubtitlePageRow $pageRow */
$row = $pageRow->listing;
$formatter = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$when = static fn(?string $at): string => $formatter !== null ? $formatter->eventHtml($at) : ViewEscape::escape((string) $at);
$checked = $pageRow->status === NewSubtitlesView::Checked;
$ignored = $pageRow->status === NewSubtitlesView::Ignored;
$waiting = $pageRow->status === NewSubtitlesView::Waiting;
$justIgnored = $ignored && $pageRow->justMarked;
$name = NewSubtitleRowText::file($row);
$episode = NewSubtitleRowText::episode($row);
[$videoName, $videoDetail] = $pageRow->videoLines();
// A video named by its file name shows the whole name in a tooltip, on the line that holds it, because the column cuts its end.
$fileTip = $pageRow->videoNamedByFile ? ' data-tooltip="' . ViewEscape::escape($pageRow->videoFileName) . '"' : '';
$nameTip = $pageRow->videoEdition === '' ? $fileTip : '';
$detailTip = $pageRow->videoEdition === '' ? '' : $fileTip;
$stillInSync = $waiting && NewSubtitleRowText::offersStillInSync($row);
$reviewUrl = $pageRow->reviewUrl();
$trashUrl = $pageRow->trashUrl();
$manager = $pageRow->managerName();
$askVals = static fn(string $action): string => ViewEscape::jsonAttribute(['ids[]' => (string) $row->id, 'action' => $action]);
// A request Library Access refuses, as Read Only does, draws as a button that is off, which says
// why and sends nothing. It is `aria-disabled` rather than `disabled`, as the row's other off
// buttons are, so the keyboard still reaches it and a screen reader reads its reason.
$refused = $pageRow->refusal !== '' ? ' aria-disabled="true" data-tooltip="' . ViewEscape::escape($pageRow->refusal) . '"' : '';
$askSync = $refused !== ''
    ? '<button type="button" class="btn alert-chip-action" data-row-action="ask-sync"' . $refused . '>' . Icon::SubtitleAskSync->html() . ' Ask Bazarr to Sync</button>'
    : '<button type="button" class="btn alert-chip-action" hx-post="/ui/new-subtitles/ask" hx-vals="' . $askVals('resync') . '" hx-target="#new-subtitles-sink" hx-swap="innerHTML" data-row-action="ask-sync"'
        . ' data-tooltip="' . ViewEscape::escape('Ask ' . $manager . ' to sync this subtitle with the sound of its video, which takes about a minute.') . '">'
        . Icon::SubtitleAskSync->html() . ' Ask Bazarr to Sync</button>';
$requestLine = $pageRow->requestLine();
// A flag's box opens and closes around its icon, which the template writes between them, and
// says the flag's name only while the flag is on.
// Every flag that is on lights in the teal, and Forced carries the modifier that lights it in the gold.
$flagStart = static fn(TrackFlag $flag, bool $on): string => '<span class="sm-flag'
    . ($flag === TrackFlag::Forced ? ' sm-flag--forced' : '')
    . ($on ? ' is-on' : '') . '"' . ($on ? ' data-tooltip="' . ViewEscape::escape($flag->title()) . '"' : '') . '>';
$flagEnd = static fn(bool $on, string $title): string => ($on ? '<span class="sr-only">' . ViewEscape::escape($title) . '</span>' : '') . '</span>';
$languageNames = $pageRow->languages();
// A VobSub file can hold several languages, and its tooltip names those that do not fit.
$languageFlag = static function (string $code, string $languageName): string {
    $flagSpec = AutomaticIcon::LanguageFlag->iconSpec($code, new LanguageFlags());

    return $flagSpec === null ? '' : (FlagIcon::renderFlagImg($flagSpec, $languageName, nameBeside: true) ?? '');
};
$markVals = ViewEscape::jsonAttribute(['ids[]' => (string) $row->id, 'kind' => $stillInSync ? 'still_in_sync' : 'marked']);
$whenHtml = match (true) {
    $justIgnored => 'Ignored just now',
    $pageRow->justMarked => 'Checked just now',
    $ignored => 'Ignored ' . $when($pageRow->ignoredAt),
    $checked => 'Checked ' . $when($row->checkedAt),
    default => $when($row->listedAt),
};
?>
<div class="ns-row<?= $checked || $justIgnored ? ' is-checked' : '' ?>" id="new-subtitle-<?= ViewEscape::escape($row->id) ?>" data-new-subtitle-row data-id="<?= ViewEscape::escape($row->id) ?>"<?= $pageRow->justMarked ? ' data-just-marked' : '' ?>
     data-track="<?= $row->isTrack() ? '1' : '0' ?>"<?= $row->isTrack() ? '' : ' data-file="' . ViewEscape::escape($row->mediaFileId) . '"' ?> data-group="<?= ViewEscape::escape($row->groupKey()) ?>" data-review-url="<?= ViewEscape::escape($reviewUrl) ?>"<?= $pageRow->readsAfterDrawing() ? ' data-unread' : '' ?><?= $pageRow->speechWaits() ? ' data-speech-wait' : '' ?><?= $pageRow->waitsForManager() && $pageRow->request !== null ? ' data-subtitle-request="' . ViewEscape::escape($pageRow->request->id) . '"' : '' ?><?= $pageRow->factsWaitUrl === '' ? '' : ' data-facts-wait="' . ViewEscape::escape($pageRow->factsWaitUrl) . '" data-facts-video="' . ViewEscape::escape($pageRow->factsWaitVideo ?? $row->mediaFileId) . '"' ?><?= $pageRow->labelWaitUrl === '' || $pageRow->videoId === null ? '' : ' data-label-video="' . ViewEscape::escape($pageRow->videoId) . '" data-label-wait="' . ViewEscape::escape($pageRow->labelWaitUrl) . '"' ?>
     <?= ($oob ?? false) ? 'hx-swap-oob="outerHTML"' : '' ?><?= RowMenu::row('new-subtitle', $name) ?><?= $row->isTrack() ? '' : RowMenu::paths([['path' => $row->filePath, 'folder' => false]]) ?>>
    <span class="ns-cell-check">
        <?php if (!$ignored): ?>
            <label class="checkbox-hit-area"><input type="checkbox" class="ns-select" name="ids[]" value="<?= ViewEscape::escape($row->id) ?>" data-action-change="new-subtitles.select"
                   aria-label="Select <?= ViewEscape::escape(($videoName !== '' ? $videoName . ', ' : '') . $name) ?>"<?= $waiting ? '' : ' disabled' ?>><span class="checkbox-hit-area__ring"></span></label>
        <?php endif; ?>
    </span>
    <span class="ns-video"><?php if ($videoName !== ''): ?><span class="ns-video-name<?= $episode !== '' ? ' ns-video-name--episode' : '' ?>"<?= $nameTip ?>><?= ViewEscape::name($videoName) ?></span><?php if ($videoDetail !== ''): ?><span class="ns-video-detail"<?= $detailTip ?>><?= ViewEscape::name($videoDetail) ?></span><?php endif; ?><?php endif; ?></span>
    <span class="ns-facts">
        <span class="ns-subtitle">
            <span class="ns-lang">
                <?php if ($row->isTrack()): ?>
                    <span class="sm-tn" data-tooltip="The number of this subtitle track inside the video"><span class="sr-only">Track </span><?= ViewEscape::escape((string) $row->trackNumber) ?><span class="sr-only">,</span></span>
                <?php endif; ?>
                <?php if ($languageNames === []): ?>
                    <span class="sm-muted">No language</span>
                <?php else: ?>
                    <?php if (count($languageNames) === 1): ?><?= $languageFlag((string) array_key_first($languageNames), (string) reset($languageNames)) ?><?php endif; ?><span class="ns-lang-name"<?= count($languageNames) > 1 ? ' data-tooltip="' . ViewEscape::escape(implode(', ', $languageNames)) . '"' : '' ?>><?= ViewEscape::name(implode(', ', $languageNames)) ?></span>
                <?php endif; ?>
            </span>
            <?php if ($row->isTrack()): ?>
                <?php if ($pageRow->trackTitle !== ''): ?>
                    <span class="ns-subtitle-detail"><span class="ns-subtitle-text" data-tooltip="<?= ViewEscape::escape($pageRow->trackTitle) ?>"><?= ViewEscape::name($pageRow->trackTitle) ?></span></span>
                <?php endif; ?>
            <?php else: ?>
                <span class="ns-subtitle-detail">
                    <span class="ns-subtitle-text" data-tooltip="<?= ViewEscape::escape($row->fileName) ?>"><?= ViewEscape::name($pageRow->nameAfterVideo()) ?></span>
                    <button type="button" class="ns-copy" data-action="new-subtitles.copy-path" data-path="<?= ViewEscape::escape($row->filePath) ?>"
                            data-tooltip="Copy the full path: <?= ViewEscape::escape($row->filePath) ?>" aria-label="Copy the full path of this subtitle file, <?= ViewEscape::escape($row->filePath) ?>">
                        <?= Icon::CopyOutline->html() ?>
                    </button>
                </span>
            <?php endif; ?>
        </span>
        <span class="sm-ty ns-flags">
            <?php foreach ($pageRow->flags() as ['flag' => $flag, 'on' => $on]): ?>
                <?= $flagStart($flag, $on) ?><i class="fa-solid <?= ViewEscape::escape($flag->glyph()) ?>" aria-hidden="true"></i><?= $flagEnd($on, $flag->title()) ?>
            <?php endforeach; ?>
        </span>
        <span class="ns-source">
            <span class="ns-source-what"><?= Icon::ofSubtitleSource($row->source)->html() ?> <?= ViewEscape::escape(NewSubtitleRowText::sourceLabel($row->source)) ?></span>
            <?php // The provider and the score the subtitle manager recorded, with what the subtitle matched in its tooltip.?>
            <?php $download = $pageRow->downloadText(); ?>
            <?php if ($download !== null): ?>
                <span class="ns-download" data-tooltip="<?= ViewEscape::escape($download->sentence()) ?>" tabindex="0" aria-label="<?= ViewEscape::escape($download->sentence()) ?>"><?= ViewEscape::escape($download->line()) ?></span>
                <?php if ($download->syncLine() !== ''): ?>
                    <span class="ns-download" data-tooltip="<?= ViewEscape::escape($download->syncSentence()) ?>" tabindex="0" aria-label="<?= ViewEscape::escape($download->syncSentence()) ?>"><?= ViewEscape::escape($download->syncLine()) ?></span>
                <?php endif; ?>
            <?php endif; ?>
            <?php // While the background reads the subtitle manager's history, a short wait sits on the line of when, so the row keeps the height a read that found nothing gives it, and the row draws again when the read lands.?>
            <?php // A read no subtitle manager answered says so in place of the hourglass, with when Tabularr asks again in the tooltip.?>
            <?php
            $waitLine = $download === null ? $pageRow->downloadWaitLine() : '';
            $failed = $waitLine !== '' && $pageRow->downloadFailed();
            $againTime = $formatter?->dateAndTime($pageRow->downloadAgainAt)['time'] ?? (string) $pageRow->downloadAgainAt;
            $waitSentence = $failed ? $pageRow->downloadAgainSentence($againTime) : $pageRow->downloadWaitSentence();
            ?>
            <span class="ns-when<?= $waitLine === '' ? '' : ' ns-when--waiting' ?>"><?= $whenHtml ?><?php if ($waitLine !== ''): ?><span class="ns-download ns-download--waiting<?= $failed ? ' ns-download--failed' : '' ?>" data-download-owed data-tooltip="<?= ViewEscape::escape($waitSentence) ?>" tabindex="0" aria-label="<?= ViewEscape::escape($waitSentence) ?>"><?= $failed ? Icon::StatusWarning->html() : Icon::SubtitleDownloadWaiting->html() ?> <?= ViewEscape::escape($waitLine) ?></span><?php endif; ?></span>
        </span>
    </span>
    <span class="ns-alerts">
        <?php if ($checked): ?>
            <?php // A checked row says so as a state, in the chip every state of the cell takes, so it does not read as a second Checked button.?>
            <?= AlertChip::state('Checked', BadgeTone::Success) ?>
        <?php elseif ($justIgnored): ?>
            <?= AlertChip::state('Ignored', BadgeTone::Neutral) ?>
        <?php else: ?>
            <?php if ($pageRow->alerts->isQuiet()): ?>
                <span class="ns-ok" data-tooltip="<?= ViewEscape::escape($pageRow->alerts->measured) ?>" tabindex="0" role="img" aria-label="<?= ViewEscape::escape('Nothing asks for a look. ' . $pageRow->alerts->measured) ?>"><?= Icon::SubtitleNothingToSay->html() ?></span>
            <?php endif; ?>
            <?php foreach ($pageRow->alerts->alerts as $alert): ?>
                <?php $alertIcon = $alert->speech ? Icon::SubtitleSpeech : null; ?>
                <?php if ($alert->step !== null): ?>
                    <?= AlertChip::action($alert->label, $alert->sentence . ' ' . $alert->stepSentence(), $alert->tone, [
                        'data-action' => 'new-subtitles.review',
                        'data-url' => $pageRow->reviewUrl($alert->speed->value ?? '', $alert->offsetMs, $alert->step, $alert->check, $alert->labelValues),
                        'data-row-action' => 'alert-step',
                        'data-step' => $alert->step->value,
                    ], $alertIcon, $alert->isQuietSpeech()) ?>
                <?php else: ?>
                    <?= AlertChip::note($alert->label, $alert->sentence, $alert->tone, $alertIcon) ?>
                <?php endif; ?>
                <?php if ($alert->opensBasicSync() && $waiting): ?>
                    <button type="button" class="btn alert-chip-action" data-action="new-subtitles.review" data-url="<?= ViewEscape::escape($pageRow->reviewUrl($alert->speed->value ?? '', $alert->offsetMs)) ?>"
                            data-tooltip="<?= ViewEscape::escape($alert->basicSyncTooltip()) ?>">
                        <?= Icon::SubtitleBasicSync->html() ?> Basic Sync
                    </button>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($pageRow->offersSpeechSync()): ?>
                <button type="button" class="btn alert-chip-action" data-action="new-subtitles.review" data-url="<?= ViewEscape::escape($pageRow->reviewUrl('', null, SubtitleAction::SpeechSync)) ?>" data-row-action="speech-sync"
                        data-tooltip="Open Edit Subtitles on Sync to Audio."><?= Icon::SubtitleSpeech->html() ?> Sync to Audio</button>
            <?php endif; ?>
            <?php if ($pageRow->speechWaits()): ?>
                <span class="ns-request ns-request--waiting" role="status" data-speech-waits><?= Icon::BusySpinner->html('fa-spin') ?> Checking against the audio</span>
            <?php elseif ($waiting && $pageRow->offersSpeechCheck): ?>
                <button type="button" class="btn alert-chip-action" hx-post="/ui/new-subtitles/check-speech" hx-vals="<?= ViewEscape::jsonAttribute(['ids[]' => (string) $row->id]) ?>" hx-target="#new-subtitles-sink" hx-swap="innerHTML" data-row-action="check-speech"
                        data-tooltip="Check the lines against the audio of the video in the background."><?= Icon::SubtitleSpeech->html() ?> Check Against Audio</button>
                <?php if ($pageRow->speechHint): ?>
                    <a class="ns-speech-hint" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Scanning, setting: SpeechCheckSetting::KEY)) ?>"
                       data-tooltip="Open the setting that checks every new subtitle against the audio by itself.">Always Check Against Audio</a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($pageRow->waitsForManager()): ?>
                <span class="ns-request ns-request--waiting" role="status"><?= Icon::BusySpinner->html('fa-spin') ?> <?= ViewEscape::escape($requestLine) ?></span>
            <?php elseif ($pageRow->requestFailed()): ?>
                <?= AlertChip::note($pageRow->requestFailedLabel(), $requestLine, BadgeTone::Danger) ?>
            <?php elseif ($requestLine !== ''): ?>
                <span class="ns-request"><?= ViewEscape::escape($requestLine) ?></span>
                <?php if ($pageRow->syncCompareUrl() !== ''): ?>
                    <button type="button" class="btn alert-chip-action" hx-get="<?= ViewEscape::escape($pageRow->syncCompareUrl()) ?>" hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-row-action="compare-sync"
                            data-tooltip="<?= ViewEscape::escape('Compare the subtitle before and after ' . $manager . "'s sync.") ?>"><?= Icon::CompareVersions->html() ?> Compare</button>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($waiting && $pageRow->offersResync() && $pageRow->alerts->opensBasicSync()): ?>
                <?= $askSync ?>
            <?php endif; ?>
        <?php endif; ?>
    </span>
    <span class="ns-actions">
        <?php if ($waiting && $pageRow->managerConnected): ?>
            <?php $rejectOff = $pageRow->rejectOff(); ?>
            <?php if ($rejectOff !== ''): ?>
                <button type="button" class="btn btn--sm btn--danger ns-icon-btn" aria-disabled="true" data-tooltip="<?= ViewEscape::escape($rejectOff) ?>" data-row-action="blacklist" aria-label="Delete and Blacklist"><?= Icon::SubtitleBlacklist->html() ?></button>
            <?php else: ?>
                <button type="button" class="btn btn--sm btn--danger ns-icon-btn" hx-post="/ui/new-subtitles/ask" hx-vals="<?= $askVals('reject') ?>" hx-target="#new-subtitles-sink" hx-swap="innerHTML"
                        hx-confirm="<?= ViewEscape::escape($manager . ' deletes this subtitle file, keeps it on its blacklist so it is never downloaded again, and searches for another subtitle for the video. The subtitle it finds arrives on this page.') ?>"
                        data-confirm-title="Delete and Blacklist This Subtitle?" data-confirm-variant="danger" data-confirm-ok="Delete and Blacklist"
                        data-row-action="blacklist" data-tooltip="<?= ViewEscape::escape('Ask ' . $manager . ' to delete this subtitle, blacklist it, and search for another.') ?>" aria-label="Delete and Blacklist"><?= Icon::SubtitleBlacklist->html() ?></button>
            <?php endif; ?>
        <?php endif; ?>
        <button type="button" class="btn btn--sm" data-tooltip="Play this subtitle with its video in Edit Subtitles." aria-label="Review"
                data-action="new-subtitles.review" data-url="<?= ViewEscape::escape($reviewUrl) ?>" data-row-action="review"><?= Icon::SubtitleReview->html() ?><span class="ns-btn-label">Review</span></button>
        <?php if ($ignored): ?>
            <button type="button" class="btn btn--sm" data-tooltip="List this subtitle on Waiting again." aria-label="Stop Ignoring"
                    hx-post="/ui/new-subtitles/stop-ignoring" hx-vals="<?= ViewEscape::jsonAttribute(['ids[]' => (string) $row->id]) ?>" hx-include="#new-subtitles-filters" hx-target="#new-subtitles" hx-swap="innerHTML" data-row-action="stop-ignoring"><?= Icon::SubtitleStopIgnoring->html() ?><span class="ns-btn-label">Stop Ignoring</span></button>
        <?php elseif ($waiting): ?>
            <?php $trashOff = $pageRow->trashOff(); ?>
            <?php if ($trashOff !== ''): ?>
                <button type="button" class="btn btn--sm btn--danger ns-icon-btn" aria-disabled="true" data-tooltip="<?= ViewEscape::escape($trashOff) ?>" data-row-action="trash" aria-label="Move to Trash"><?= Icon::DeleteItem->html() ?></button>
            <?php else: ?>
                <button type="button" class="btn btn--sm btn--danger ns-icon-btn" data-action="new-subtitles.open" data-url="<?= ViewEscape::escape($trashUrl) ?>"
                        data-row-action="trash" data-tooltip="Move this subtitle file to the trash." aria-label="Move to Trash"><?= Icon::DeleteItem->html() ?></button>
            <?php endif; ?>
            <?php if ($stillInSync): ?>
                <button type="button" class="btn btn--sm btn--primary" data-tooltip="Mark this subtitle as still fitting the changed video." aria-label="Still Fits the Video"
                        hx-post="/ui/new-subtitles/check" hx-vals="<?= $markVals ?>" hx-target="#new-subtitles-sink" hx-swap="innerHTML" data-row-action="still-in-sync"><?= Icon::SubtitleStillInSync->html() ?><span class="ns-btn-label">Still Fits the Video</span></button>
            <?php else: ?>
                <button type="button" class="btn btn--sm btn--primary" data-tooltip="Mark this subtitle as checked, which takes it off Waiting." aria-label="Checked"
                        hx-post="/ui/new-subtitles/check" hx-vals="<?= $markVals ?>" hx-target="#new-subtitles-sink" hx-swap="innerHTML" data-row-action="mark-checked"><?= Icon::SubtitleMarkChecked->html() ?><span class="ns-btn-label">Checked</span></button>
            <?php endif; ?>
        <?php endif; ?>
    </span>
</div>
