<?php

declare(strict_types=1);

use App\Core\Utils\Json;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\AlertChip;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\NewSubtitleAlert;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * The strip along the bottom of Edit Subtitles opened from a New Subtitles row, where the
 * dialog's action buttons sit.
 *
 * Its callout shows only what asks for a look, as the short labels the row's Alerts column shows,
 * each with its whole sentence in its tooltip, after the one sentence of why a row waits again,
 * such as that the video changed since the check. A row that nothing asks a look for has no
 * callout, because the page the person came from already says where the subtitle came from. After
 * an action the callout says what was done, and for a row that is checked or ignored it says so.
 *
 * The buttons sit in a row of their own below the callout: Back to New Subtitles at the far left,
 * and at the right Ignore, then Checked at the far right, or Still Fits the Video after the video
 * changed. When the row's timing comparison found a Basic Sync change, a Basic Sync button before
 * them opens Basic Sync on the subtitle with that change filled in. The strip has no Clean button,
 * because the action bar above the list has Clean. It runs across the dialog below both panes at
 * every width, because below 960 pixels the preview slides over the tree and would cover a strip
 * below the tree alone.
 *
 * A subtitle file a subtitle manager such as Bazarr reported also offers Ask Bazarr to Sync and
 * Delete and Blacklist, which asks first, while a subtitle manager connection is turned on and no
 * request is on its way.
 *
 * Review opens the dialog on a walk through the subtitles it shows that wait, which the strip
 * names in `data-walk` and Checked and Ignore send as `walk[]`. Each answers with the strip of the
 * next subtitle that still waits, and raises `new-subtitles-walk`, which shows that subtitle in
 * the tree, or closes the dialog when none is left. A count beside Checked, such as "2 of 5
 * still wait", says how many subtitles of the walk still wait, this one with them, and is drawn
 * again when another tab checks one of them, and the tooltip of Checked says whether it shows the
 * next subtitle or closes the dialog. When the selection
 * Review was pressed on held subtitles the dialog could not show, such as a subtitle file that is
 * not on disk, a warning above the callout says how many and that the New Subtitles page reviews
 * them. The strip keeps that number in `data-missing`, and Checked and Ignore send it as
 * `missing`, so the strip of every step of the walk says it.
 *
 * An alert that a step of Edit Subtitles fixes is a button that opens that step on the subtitle,
 * as the alert on the row does, and the strip names every such step in `data-alert-steps`, which
 * the dialog marks in its bar of steps each time the strip is drawn, so a person who came in
 * through Review sees which steps answer the subtitle's alerts. A strip of a walk also names in
 * `data-walk-alerts` the steps of every subtitle of the walk that waits, and the dialog marks the
 * steps of each subtitle it has selected, because a step acts on all of them.
 *
 * A mark, an ignore, or a request answers with the strip again, which then says what was done,
 * and raises `new-subtitles-changed`, so the page's rows and the top bar count follow. The dialog
 * draws the strip again from GET /partials/new-subtitles/strip/{id}, by its `data-new-subtitle-id`,
 * when its tree refreshes after a step, so the strip never shows an alert a step has answered.
 *
 * @param int    $newSubtitleId The row the dialog opened from.
 * @param list<NewSubtitleAlert> $alerts What asks for a look, as the row's Alerts column labels it.
 * @param list<string> $steps  Every step of Edit Subtitles that fixes one of the row's alerts, by its action's value.
 * @param string $reason        The whole sentence of why the row waits again, or empty.
 * @param string $state         What a row that does not wait is, checked or ignored, a whole sentence, or empty.
 * @param bool   $waiting       Whether the row still waits, which offers Checked and Ignore.
 * @param bool   $stillInSync   Whether Checked reads Still Fits the Video, after the video changed.
 * @param string $done          What the strip's last action did, a whole sentence, or empty.
 * @param string $syncSpeed     The Basic Sync speed the row's timing comparison found, or empty.
 * @param int|null $syncOffset  The Basic Sync offset in milliseconds the row's timing comparison found, or null.
 * @param string $manager       The subtitle manager that reported the subtitle, such as Bazarr.
 * @param bool   $offersReject  Whether the strip offers Delete and Blacklist.
 * @param bool   $offersResync  Whether the strip offers Ask Bazarr to Sync.
 * @param string $request       What the row's newest request to the subtitle manager is doing or did, or empty.
 * @param string $refusal       Why Library Access turns both requests off, such as Read Only, or empty.
 * @param list<int> $walk       The rows of the dialog's walk, or none when Review did not open it.
 * @param list<array{id: int, steps: array<string, list<string>>}> $walkAlerts For each row of the walk that waits, the steps that fix its alerts with the labels of the alerts each answers.
 * @param int    $left          How many rows of the walk still wait, this one with them.
 * @param int    $total         How many rows the walk holds.
 * @param int    $missing       How many subtitles of the selection the dialog could not show.
 * @param mixed  $helpTopics    The topics the help pages claim, which the question beside the reason needs.
 */

$newSubtitleId = is_int($newSubtitleId ?? null) ? $newSubtitleId : 0;
$alerts = array_values(array_filter(is_array($alerts ?? null) ? $alerts : [], static fn(mixed $alert): bool => $alert instanceof NewSubtitleAlert));
$steps = array_values(array_filter(is_array($steps ?? null) ? $steps : [], 'is_string'));
$reason = is_string($reason ?? null) ? $reason : '';
$state = is_string($state ?? null) ? $state : '';
$waiting = ($waiting ?? false) === true;
$stillInSync = ($stillInSync ?? false) === true;
$done = is_string($done ?? null) ? $done : '';
$syncSpeed = is_string($syncSpeed ?? null) ? $syncSpeed : '';
$syncOffset = is_int($syncOffset ?? null) ? $syncOffset : null;
$manager = is_string($manager ?? null) ? $manager : '';
$offersReject = ($offersReject ?? false) === true;
$offersResync = ($offersResync ?? false) === true;
$request = is_string($request ?? null) ? $request : '';
$refusal = is_string($refusal ?? null) ? $refusal : '';
$walk = array_values(array_filter(is_array($walk ?? null) ? $walk : [], 'is_int'));
$walkAlerts = array_values(array_filter(is_array($walkAlerts ?? null) ? $walkAlerts : [], 'is_array'));
$left = is_int($left ?? null) ? $left : 1;
$total = is_int($total ?? null) ? $total : 1;
$missing = is_int($missing ?? null) ? max(0, $missing) : 0;
$walkVals = [...($walk === [] ? [] : ['walk[]' => array_map('strval', $walk)]), ...($missing > 0 ? ['missing' => (string) $missing] : [])];
$missingLine = match (true) {
    $missing === 1 => '1 of the selected subtitles is not in Edit Subtitles, so review it on the New Subtitles page.',
    $missing > 1 => $missing . ' of the selected subtitles are not in Edit Subtitles, so review them on the New Subtitles page.',
    default => '',
};
// Checked moves on while another subtitle of the walk waits, and closes the dialog after the last.
$movesOn = $left > 1;
$askVals = static fn(string $action): string => ViewEscape::jsonAttribute(['ids[]' => (string) $newSubtitleId, 'action' => $action, 'strip' => '1']);
$vals = static fn(string $kind): string => ViewEscape::jsonAttribute(['ids[]' => (string) $newSubtitleId, 'kind' => $kind, 'strip' => '1', ...$walkVals]);
// A request Library Access refuses draws as a button that is off, which says why and sends nothing.
// It is `aria-disabled` rather than `disabled`, as the off buttons of a row of New Subtitles are,
// so the keyboard still reaches it and a screen reader reads its reason.
$refused = ' aria-disabled="true" data-tooltip="' . ViewEscape::escape($refusal) . '"';

// What the callout says: what was done, or what the row is, or why it waits again with its alerts.
// The sentence of why a checked subtitle waits again asks the question its help answers.
$ask = LearnMore::html(HelpSubject::NewSubtitleWaitsAgain->topic(), $helpTopics ?? null, 'Why does a checked subtitle wait again?');
$shown = $reason === '' ? '' : '<span class="ns-strip-reason">' . OptionName::marked($reason) . ($ask === '' ? '' : ' ' . $ask) . '</span>';
// Each alert is the alert chip the row draws, so the strip's chips are as tall and as wide as the row's.
foreach ($alerts as $alert) {
    $icon = $alert->speech ? Icon::SubtitleSpeech : null;
    if ($alert->step === null) {
        $shown .= AlertChip::note($alert->label, $alert->sentenceInEditSubtitles(), $alert->tone, $icon);
        continue;
    }
    $shown .= AlertChip::action($alert->label, $alert->sentenceInEditSubtitles() . ' ' . $alert->stepSentenceInEditSubtitles(), $alert->tone, [
        'data-action' => 'subtitles.open-step',
        'data-step' => $alert->step->value,
        ...($alert->speed === null ? [] : ['data-speed' => $alert->speed->value]),
        ...($alert->offsetMs === null ? [] : ['data-offset' => (string) $alert->offsetMs]),
        ...($alert->stepOptions() === [] ? [] : ['data-step-options' => (string) Json::encodeValue($alert->stepOptions())]),
        ...($alert->step !== SubtitleAction::Label || $alert->labelValues === [] ? [] : ['data-label-values' => (string) Json::encodeValue($alert->labelValues)]),
    ], $icon);
}
if ($request !== '') {
    $shown .= '<span class="ns-strip-request">' . ViewEscape::escape($request) . '</span>';
}
$callout = match (true) {
    $done !== '' => ViewEscape::escape($done),
    $state !== '' => ViewEscape::escape($state),
    $shown !== '' => '<span class="ns-strip-alerts">' . $shown . '</span>',
    default => '',
};

$buttons = '';
if ($syncOffset !== null && $done === '') {
    $buttons .= '<button type="button" class="btn btn--sm" data-action="subtitles.open-sync" data-speed="' . ViewEscape::escape($syncSpeed !== '' ? $syncSpeed : 'none') . '" data-offset="' . ViewEscape::escape((string) $syncOffset) . '"'
        . ' data-tooltip="Open Basic Sync with the offset and speed the timing comparison found filled in">'
        . Icon::SubtitleBasicSync->html() . ' Basic Sync</button>';
}
if ($offersResync && $done === '' && $refusal !== '') {
    $buttons .= '<button type="button" class="btn btn--sm"' . $refused . '>' . Icon::SubtitleAskSync->html() . ' Ask Bazarr to Sync</button>';
} elseif ($offersResync && $done === '') {
    $buttons .= '<button type="button" class="btn btn--sm" data-strip-ask="resync" hx-post="/ui/new-subtitles/ask" hx-vals="' . $askVals('resync') . '" hx-target="#new-subtitles-strip" hx-swap="outerHTML"'
        . ' data-tooltip="' . ViewEscape::escape('Ask ' . $manager . ' to sync this subtitle with the sound of its video, which takes about a minute.') . '">'
        . Icon::SubtitleAskSync->html() . ' Ask Bazarr to Sync</button>';
}
if ($offersReject && $done === '' && $refusal !== '') {
    $buttons .= '<button type="button" class="btn btn--sm btn--danger"' . $refused . '>' . Icon::SubtitleBlacklist->html() . ' Delete and Blacklist</button>';
} elseif ($offersReject && $done === '') {
    $buttons .= '<button type="button" class="btn btn--sm btn--danger" hx-post="/ui/new-subtitles/ask" hx-vals="' . $askVals('reject') . '" hx-target="#new-subtitles-strip" hx-swap="outerHTML"'
        . ' hx-confirm="' . ViewEscape::escape($manager . ' deletes this subtitle file, keeps it on its blacklist so it is never downloaded again, and searches for another subtitle for the video. The subtitle it finds arrives on the New Subtitles page.') . '"'
        . ' data-confirm-title="Delete and Blacklist This Subtitle?" data-confirm-variant="danger" data-confirm-ok="Delete and Blacklist">'
        . Icon::SubtitleBlacklist->html() . ' Delete and Blacklist</button>';
}
if ($waiting) {
    $then = $movesOn ? ' and show the next subtitle that waits' : ' and close Edit Subtitles, as no other subtitle waits';
    $buttons .= '<button type="button" class="btn btn--sm" hx-post="/ui/new-subtitles/ignore" hx-vals="' . $vals('') . '" hx-target="#new-subtitles-strip" hx-swap="outerHTML" data-tooltip="' . ViewEscape::escape(($walk === [] ? 'Take this subtitle off Waiting without checking it' : 'Take this subtitle off Waiting unchecked' . $then) . '.') . '">'
        . Icon::SubtitleIgnore->html() . ' Ignore</button>';
    if ($total > 1) {
        $buttons .= '<span class="ns-strip-left">' . ViewEscape::escape($left . ' of ' . $total . ($left === 1 ? ' still waits' : ' still wait')) . '</span>';
    }
    $check = ' hx-post="/ui/new-subtitles/check" hx-target="#new-subtitles-strip" hx-swap="outerHTML"';
    $buttons .= $stillInSync
        ? '<button type="button" class="btn btn--sm btn--primary"' . $check . ' hx-vals="' . $vals('still_in_sync') . '" data-tooltip="' . ViewEscape::escape('Mark this subtitle as still fitting the changed video' . ($walk === [] ? '' : $then) . '.') . '">' . Icon::SubtitleStillInSync->html() . ' Still Fits the Video</button>'
        : '<button type="button" class="btn btn--sm btn--primary"' . $check . ' hx-vals="' . $vals('marked') . '" data-tooltip="' . ViewEscape::escape(($walk === [] ? 'Mark this subtitle as checked, which takes it off Waiting' : 'Mark this subtitle as checked' . $then) . '.') . '">' . Icon::SubtitleMarkChecked->html() . ' Checked</button>';
}
?>
<div class="ns-strip" id="new-subtitles-strip" data-new-subtitle-id="<?= ViewEscape::escape($newSubtitleId) ?>" data-alert-steps="<?= ViewEscape::escape(implode(' ', $steps)) ?>"<?= $walk === [] ? '' : ' data-walk="' . ViewEscape::escape(implode(' ', $walk)) . '" data-walk-alerts="' . ViewEscape::jsonAttribute($walkAlerts) . '"' ?><?= $missing > 0 ? ' data-missing="' . ViewEscape::escape($missing) . '"' : '' ?> role="region" aria-label="New Subtitles" aria-live="polite">
    <?php if ($missingLine !== ''): ?>
        <?= Callout::html(ViewEscape::escape($missingLine), CalloutTone::Warning, Icon::StatusWarning, small: true, extra: 'ns-strip-callout') ?>
    <?php endif; ?>
    <?php if ($callout !== ''): ?>
        <?= Callout::html($callout, CalloutTone::Info, $done !== '' ? Icon::StatusSuccess : Icon::StatusInfo, small: true, extra: 'ns-strip-callout') ?>
    <?php endif; ?>
    <div class="ns-strip-actions">
        <a class="btn btn--sm btn--ghost" data-action="new-subtitles.back" href="<?= ViewEscape::escape(AppLink::url(AppDestination::NewSubtitles)) ?>"><?= Icon::BackToNewSubtitles->html() ?> Back to New Subtitles</a>
        <span class="ns-strip-end"><?= $buttons ?></span>
    </div>
</div>
