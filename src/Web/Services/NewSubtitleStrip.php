<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\NameMark;
use App\Web\Presenters\NewSubtitleAlert;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitleRowText;
use App\Web\Presenters\NewSubtitlesView;
use App\Web\Services\SubtitleManager\SubtitleAction;
use App\Web\Services\SubtitleManager\SubtitleTree;
use App\Web\Templating\ViewRenderer;

/**
 * Draws the strip at the bottom of Edit Subtitles that a New Subtitles row's Review opens the
 * dialog with: what asks for a look, as the short labels the row's Alerts column shows, the one
 * sentence of why a row waits again, and Back to New Subtitles, Ignore, and Checked, with Ask
 * Bazarr to Sync and Delete and Blacklist for a subtitle file a subtitle manager reported. A row
 * that is gone draws no strip, so the dialog opens as it would anywhere else.
 *
 * Review opens the dialog on a walk through the subtitles it shows that wait, as
 * {@see NewSubtitleWalk} orders them, and the strip carries the walk, so Checked and Ignore move
 * on to the next subtitle that still waits and a count beside Checked says how many are left.
 */
readonly class NewSubtitleStrip
{
    public function __construct(
        private NewSubtitlesPage $page,
        private ViewRenderer $viewRenderer,
    ) {}

    /**
     * The strip of one row, or empty when the row is gone.
     *
     * @param string $done What the strip's last action did, a whole sentence, or empty.
     * @param bool $readMissing Whether to read the facts of a subtitle nothing has read yet, as a
     *     strip drawn again after a step does, because the step may have written a new version.
     * @param list<int> $walk The rows of the dialog's walk, or none when Review did not open it.
     * @param int $missing How many subtitles of the selection Review was pressed on the dialog could not show.
     */
    public function html(int $newSubtitleId, string $done = '', bool $readMissing = false, array $walk = [], int $missing = 0): string
    {
        $fields = $this->fields($newSubtitleId, $done, $readMissing, $walk, $missing);

        return $fields === null ? '' : $this->viewRenderer->render('partials/new-subtitles-strip.php', $fields);
    }

    /**
     * The values partials/new-subtitles-strip.php draws for one row, or null when the row is
     * gone. Edit Subtitles includes the partial with them, so its view prints no markup it was
     * handed.
     *
     * `alerts` is what asks for a look, as the row's Alerts column labels it, and `reason` the
     * whole sentence of why the row waits again, and both are empty for a row that does not
     * wait, whose `state` says that it is checked or ignored.
     *
     * `steps` is every step of Edit Subtitles that fixes one of the row's alerts, the alert of
     * why it waits again with them, by {@see SubtitleAction}'s value, which the dialog marks in
     * its bar, and is empty for a row that does not wait.
     *
     * `syncSpeed` and `syncOffset` are the Basic Sync change the row's timing comparison found,
     * which the strip's Basic Sync button opens Basic Sync with, and are empty and null when the
     * comparison found none.
     *
     * `manager` names the subtitle manager that reported the subtitle, `offersReject` and
     * `offersResync` say whether the strip offers Delete and Blacklist and Ask Bazarr to Sync, and
     * `request` is what the row's newest request to the subtitle manager is doing or did, or empty,
     * and `refusal` is why Library Access turns both requests off, or empty.
     *
     * `walk` is the rows of the dialog's walk, which Checked and Ignore send, `left` how many of
     * them still wait, and `total` how many it holds, which the count beside Checked shows.
     * `walkAlerts` names, for each row of the walk that waits and has an alert a step fixes, those
     * steps with the labels of the alerts each answers, so the dialog marks in its bar the steps
     * that fix an alert of any subtitle it has selected, and not only of the one it previews.
     * `missing` is how many subtitles of the selection Review was pressed on the dialog could not
     * show, because its tree does not hold them, which the strip says and Checked and Ignore send on.
     *
     * @param string $done What the strip's last action did, a whole sentence, or empty.
     * @param bool $readMissing Whether to read the facts of a subtitle nothing has read yet.
     * @param list<int> $walk The rows of the dialog's walk, or none when Review did not open it.
     * @param int $missing How many subtitles of the selection Review was pressed on the dialog could not show.
     * @return array{newSubtitleId: int, alerts: list<NewSubtitleAlert>, steps: list<string>, reason: string, state: string, waiting: bool, stillInSync: bool, done: string, syncSpeed: string, syncOffset: int|null, manager: string, offersReject: bool, offersResync: bool, request: string, refusal: string, walk: list<int>, walkAlerts: list<array{id: int, steps: array<string, list<string>>}>, left: int, total: int, missing: int}|null
     */
    public function fields(int $newSubtitleId, string $done = '', bool $readMissing = false, array $walk = [], int $missing = 0): ?array
    {
        $row = $this->page->rowsByIds([$newSubtitleId], $readMissing)[0] ?? null;
        if ($row === null) {
            return null;
        }
        // The other rows of the walk are read from the facts already known, because reading the
        // missing ones would read every video's tracks each time the strip is drawn. A row whose
        // facts are not read yet has no alert a step fixes until they are.
        $others = array_values(array_diff($walk, [$newSubtitleId]));
        $rows = [$newSubtitleId => $row];
        foreach ($others === [] ? [] : $this->page->rowsByIds($others) as $read) {
            $rows[$read->listing->id] = $read;
        }
        $walkAlerts = [];
        foreach ($walk as $id) {
            $steps = isset($rows[$id]) ? self::alertSteps($rows[$id]) : [];
            if ($steps !== []) {
                $walkAlerts[] = ['id' => $id, 'steps' => $steps];
            }
        }
        $sync = null;
        foreach ($row->alerts->alerts as $alert) {
            if ($alert->offsetMs !== null) {
                $sync = $alert;
                break;
            }
        }
        $waiting = $row->status === NewSubtitlesView::Waiting;

        return [
            'newSubtitleId' => $newSubtitleId,
            'alerts' => $waiting ? $row->alerts->asking() : [],
            'steps' => $waiting ? array_map(static fn(SubtitleAction $step): string => $step->value, $row->alerts->steps()) : [],
            'reason' => $waiting ? $row->alerts->reason : '',
            'state' => match ($row->status) {
                NewSubtitlesView::Checked => NameMark::fromStars('This subtitle is marked as checked on the *New Subtitles* page.'),
                NewSubtitlesView::Ignored => NameMark::fromStars('This subtitle is ignored on the *New Subtitles* page.'),
                default => '',
            },
            'waiting' => $waiting,
            'stillInSync' => NewSubtitleRowText::offersStillInSync($row->listing),
            'done' => $done,
            'syncSpeed' => $sync?->speed->value ?? '',
            'syncOffset' => $sync?->offsetMs,
            'manager' => $row->managerName(),
            'offersReject' => $row->offersReject(),
            'offersResync' => $row->offersResync(),
            'request' => $row->requestLine(),
            'refusal' => $row->refusal,
            'walk' => $walk,
            'walkAlerts' => $walkAlerts,
            'left' => count($this->page->waitingAmong($walk === [] ? [$newSubtitleId] : $walk)),
            'total' => max(1, count($walk)),
            'missing' => max(0, $missing),
        ];
    }

    /**
     * Each step of Edit Subtitles that fixes an alert of a row that waits, by its action's value,
     * with the labels of the alerts it answers that the strip shows, which are none for the alert
     * of why the row waits again. A row that does not wait has none.
     *
     * @return array<string, list<string>>
     */
    private static function alertSteps(NewSubtitlePageRow $row): array
    {
        if ($row->status !== NewSubtitlesView::Waiting) {
            return [];
        }
        $steps = [];
        foreach ($row->alerts->steps() as $step) {
            $steps[$step->value] = [];
        }
        foreach ($row->alerts->asking() as $alert) {
            foreach ([$alert->step, ...$alert->alsoSteps] as $step) {
                if ($step !== null && isset($steps[$step->value]) && !in_array($alert->label, $steps[$step->value], true)) {
                    $steps[$step->value][] = $alert->label;
                }
            }
        }

        return $steps;
    }

    /**
     * The walk Review opens Edit Subtitles on: the subtitles of the dialog's tree that wait on New
     * Subtitles, starting at the row Review was pressed on, or at the first selected row in the
     * tree's order for a Review of a selection.
     *
     * @param list<int> $asked The rows Review was pressed on, in the order the page lists them.
     */
    public function walk(SubtitleTree $tree, array $asked): ?NewSubtitleWalk
    {
        if ($asked === []) {
            return null;
        }
        $fileIds = [];
        foreach ($tree->videos as $video) {
            $fileIds[] = $video->videoId;
            foreach ($video->tracks as $track) {
                if ($track->subtitleFileId !== null) {
                    $fileIds[] = $track->subtitleFileId;
                }
            }
        }

        return NewSubtitleWalk::of($tree, $this->page->listingsOfFiles($fileIds), $asked);
    }

    /**
     * The row of the walk after `$marked` that still waits, coming back round to the rows before
     * it, or 0 when none is left, which closes the dialog.
     *
     * @param list<int> $walk
     */
    public function next(array $walk, int $marked): int
    {
        $at = array_search($marked, $walk, true);
        $order = $at === false ? $walk : [...array_slice($walk, $at + 1), ...array_slice($walk, 0, $at)];
        $order = array_values(array_filter($order, static fn(int $id): bool => $id !== $marked));

        return $this->page->waitingAmong($order)[0] ?? 0;
    }
}
