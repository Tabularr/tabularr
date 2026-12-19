<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAction;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitlesQuery;
use App\Web\Presenters\NewSubtitlesSelection;
use App\Web\Presenters\StatusTone;
use App\Web\Security\CsrfService;
use App\Web\Services\NewSubtitleRequests;
use App\Web\Services\NewSubtitleRows;
use App\Web\Services\NewSubtitlesMarkTask;
use App\Web\Services\NewSubtitlesPage;
use App\Web\Services\NewSubtitleStrip;
use App\Web\Templating\ViewRenderer;

/**
 * The New Subtitles page, its top bar link, and what its rows, its bar, and Edit Subtitles'
 * strip do: Mark as Checked and Still Fits the Video, Ignore, Stop Ignoring, the bar's counts, the
 * files Move to Trash takes, the facts of the rows that were not read yet, and Delete and
 * Blacklist and Ask Bazarr to Sync, which ask the subtitle manager that downloaded a subtitle.
 *
 * A mark answers with the page's rows it reached, crossed out once checked, each swapped in
 * where it was, so the rows a person has not reached stay where they are. Ignore and Stop
 * Ignoring move rows out of the status shown, so they answer with the page drawn again. Every
 * action raises `new-subtitles-changed`, which refreshes the top bar link in this tab, and the
 * notifier tells the other tabs. None of these routes is public.
 */
final class NewSubtitlesController
{
    /** The event an action raises so the top bar link and the page's counts follow. */
    public const string CHANGED_EVENT = 'new-subtitles-changed';

    /**
     * The event Checked and Ignore in the strip of Edit Subtitles raise, with the row they marked
     * and the next row of the walk that waits, or 0 when none is left.
     */
    public const string WALK_EVENT = 'new-subtitles-walk';

    /** The query that names the row whose subtitle Edit Subtitles opens on as the page loads, which a toast's Review sends. */
    public const string REVIEW_QUERY = 'review';

    public function __construct(
        private readonly NewSubtitlesPage $page,
        private readonly NewSubtitleStrip $strip,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly NewSubtitlesMarkTask $markTask,
        private readonly NewSubtitleRequests $requests,
    ) {}

    /**
     * GET /new-subtitles. With `review` naming a row, as a toast's Review sends it, the page opens
     * Edit Subtitles on that row's subtitle as it loads. A row that is gone opens nothing.
     */
    public function page(Request $request): Response
    {
        // An address that leaves out Show, Origin, Language, or Sort draws a shell whose first
        // request carries what the address names, such as a kind of alert or a status, with what
        // this browser remembers for what it leaves out, so the list is drawn once and the address
        // keeps what it names. An address that names all four is drawn at once.
        $leftOut = array_filter(['show', 'origin', 'languages', 'sort'], static fn(string $key): bool => $request->getQueryParam($key) === null);
        $query = NewSubtitlesQuery::fromRequest($request);
        $model = $leftOut === [] ? $this->page->page($query) : null;
        $reviewId = Cast::toInt($request->getQueryParam(self::REVIEW_QUERY), 0);
        $review = $reviewId > 0 ? ($this->page->rowsByIds([$reviewId])[0] ?? null) : null;
        $body = $this->viewRenderer->render('pages/new-subtitles/index.php', [
            'subtitles' => $model,
            'query' => $model === null ? $query : $query->withPage($model['page']),
            'notice' => '',
            'openReview' => $review?->reviewUrl() ?? '',
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle' => 'New Subtitles',
            'contentHtml' => $body,
            'activeNav' => 'new-subtitles',
            'topSearchValue' => '',
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    /**
     * GET /partials/new-subtitles, one page of the rows the toolbar's filters match. The answer
     * puts the page's own address in the address bar, so a reload and Back return to the same
     * view and page.
     */
    public function content(Request $request): Response
    {
        $query = NewSubtitlesQuery::fromRequest($request);

        $model = $this->page->page($query);
        $shown = $query->withPage($model['page']);

        return Response::html($this->viewRenderer->render('partials/new-subtitles-content.php', [
            'subtitles' => $model,
            'query' => $shown,
            'notice' => '',
        ]))->withHeader('HX-Push-Url', $shown->url());
    }

    /**
     * GET /partials/new-subtitles/alerts, the Alerts menu with the count of each kind of alert for
     * the filters the address names, which the list asks for once it is drawn, so the list itself
     * never waits for the counts. It changes no address.
     */
    public function alerts(Request $request): Response
    {
        $query = NewSubtitlesQuery::fromRequest($request);

        return Response::html($this->viewRenderer->render('partials/new-subtitles-alerts.php', [
            'alerts' => $this->page->alertMenu($query),
            'query' => $query,
            'lazy' => false,
        ]));
    }

    /**
     * POST /ui/new-subtitles/check, Mark as Checked or Still Fits the Video for one row or a selection.
     * `kind` is `still_in_sync` for Still Fits the Video and anything else for Mark as Checked. With
     * `strip=1` it answers Edit Subtitles' strip, and otherwise the rows of the page named in
     * `shown[]` and the rows it marked by id, each in its place.
     */
    public function check(Request $request): Response
    {
        $selection = NewSubtitlesSelection::fromRequest($request);
        if ($selection->isEmpty()) {
            return Response::html(InlineStatus::error('Choose a subtitle to mark as checked.'), 400);
        }
        $kind = $request->getStringInput('kind') === 'still_in_sync' ? SubtitleCheckKind::StillInSync : SubtitleCheckKind::Marked;
        if ($selection->matching !== null && $kind === SubtitleCheckKind::Marked && !$request->getBoolInput('strip')) {
            $size = $this->page->selectionCounts($selection)['subtitles'];
            if ($size > SettingsRegistry::NEW_SUBTITLES_MARK_IN_A_TASK_ABOVE) {
                return $this->markInATask($selection->matching, $size);
            }
        }
        $marked = $this->page->mark($selection, $kind);
        if ($marked->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($marked)), 500);
        }
        if ($request->getBoolInput('strip')) {
            $id = $selection->ids[0] ?? 0;

            return $this->walkOn($request, $id, true, $kind === SubtitleCheckKind::StillInSync ? 'This subtitle is marked as still fitting the changed video.' : 'This subtitle is marked as checked.');
        }

        $rows = array_map(static fn(NewSubtitlePageRow $row): NewSubtitlePageRow => $row->isWaiting() ? $row : $row->withJustMarked(), $this->page->rowsByIds([...$selection->ids, ...self::ids($request, 'shown')]));
        $unread = count(array_filter($rows, static fn(NewSubtitlePageRow $row): bool => $row->isWaiting() && in_array($row->listing->id, $selection->ids, true)));

        return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', [
            'rows' => $rows,
            'unread' => $unread,
            'notice' => $request->getBoolInput('bar') ? self::markedLine($marked->getValue()) : '',
        ]))->withHeader('HX-Trigger', self::CHANGED_EVENT);
    }

    /**
     * POST /ui/new-subtitles/ignore, Ignore for a selection, or for the strip's row with
     * `strip=1`.
     */
    public function ignore(Request $request): Response
    {
        $selection = NewSubtitlesSelection::fromRequest($request);
        if ($selection->isEmpty()) {
            return Response::html(InlineStatus::error('Choose a subtitle to ignore.'), 400);
        }
        $ignored = $this->page->ignore($selection);
        if ($request->getBoolInput('strip')) {
            if ($ignored->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($ignored)), 500);
            }

            return $this->walkOn($request, $selection->ids[0] ?? 0, false, NameMark::fromStars('This subtitle is ignored, and *New Subtitles* lists it on Ignored.'));
        }
        $query = NewSubtitlesQuery::fromRequest($request);
        if ($ignored->isFailure()) {
            return $this->contentResponse($query, InlineStatus::error(ReaderMessage::of($ignored)));
        }

        return $this->contentResponse($query, InlineStatus::html(
            CountFormatter::withNoun($ignored->getValue(), 'subtitle is', 'subtitles are') . NameMark::fromStars(' ignored, and *New Subtitles* lists ') . ($ignored->getValue() === 1 ? 'it' : 'them') . ' on Ignored.',
            StatusTone::Success,
        ))->withHeader('HX-Trigger', self::CHANGED_EVENT);
    }

    /** POST /ui/new-subtitles/stop-ignoring, which lists a selection on Waiting again. */
    public function stopIgnoring(Request $request): Response
    {
        $selection = NewSubtitlesSelection::fromRequest($request);
        if ($selection->isEmpty()) {
            return Response::html(InlineStatus::error(NameMark::fromStars('Choose a subtitle to list on *Waiting* again.')), 400);
        }
        $stopped = $this->page->stopIgnoring($selection);
        $query = NewSubtitlesQuery::fromRequest($request);
        if ($stopped->isFailure()) {
            return $this->contentResponse($query, InlineStatus::error(ReaderMessage::of($stopped)));
        }

        return $this->contentResponse($query, InlineStatus::html(
            CountFormatter::withNoun($stopped->getValue(), 'subtitle waits', 'subtitles wait') . NameMark::fromStars(' on *Waiting* again.'),
            StatusTone::Success,
        ))->withHeader('HX-Trigger', self::CHANGED_EVENT);
    }

    /**
     * POST /ui/new-subtitles/ask, Delete and Blacklist with `action=reject` or Ask Bazarr to Sync
     * with `action=resync`, for the rows in `ids[]`. It writes a waiting request for each and
     * starts Ask the Subtitle Manager, which sends them from the worker. The answer draws the rows
     * again, each in its place, saying that they wait, or with `strip=1` the strip of Edit
     * Subtitles, which then says what was asked.
     */
    public function ask(Request $request): Response
    {
        $ids = self::ids($request, 'ids');
        $action = SubtitleManagerRequestAction::tryFrom($request->getStringInput('action'));
        if ($ids === [] || $action === null) {
            return Response::html(InlineStatus::error('Choose a subtitle and what to ask of the subtitle manager.'), 400);
        }
        $asked = $this->requests->ask($ids, $action);
        if ($request->getBoolInput('strip')) {
            return Response::html($asked->isFailure()
                ? InlineStatus::error(ReaderMessage::of($asked))
                : $this->strip->html($ids[0], $asked->getValue()['message']))->withHeader('HX-Trigger', self::CHANGED_EVENT);
        }
        if ($asked->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', [
                'rows' => [],
                'unread' => 0,
                'notice' => InlineStatus::error(ReaderMessage::of($asked)),
            ]));
        }

        return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', [
            'rows' => $this->page->rowsByIds($ids),
            'unread' => 0,
            'notice' => InlineStatus::html($asked->getValue()['message'], StatusTone::Info),
            'requests' => $asked->getValue()['requests'],
        ]))->withHeader('HX-Trigger', self::CHANGED_EVENT);
    }

    /**
     * POST /ui/new-subtitles/check-speech, Check Against Audio for the rows in `ids[]`. It asks for a
     * check of each subtitle against the speech of its video, which Read Audio for Subtitle Checks runs in
     * the background, and draws the rows again, each in its place, saying that the check waits.
     * The rows draw again when the check lands.
     */
    public function checkSpeech(Request $request): Response
    {
        $ids = self::ids($request, 'ids');
        if ($ids === []) {
            return Response::html(InlineStatus::error('Choose a subtitle to check against the audio.'), 400);
        }
        $asked = $this->page->askSpeech($ids);
        if ($asked->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', [
                'rows' => [],
                'unread' => 0,
                'notice' => InlineStatus::error(ReaderMessage::of($asked)),
            ]));
        }

        return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', [
            'rows' => $this->page->rowsByIds($ids),
            'unread' => 0,
            'withNotice' => false,
        ]));
    }

    /**
     * GET /partials/new-subtitles/requests/{id}/compare, the compare dialog of a subtitle before
     * and after the sync a request asked the subtitle manager for.
     */
    public function compareSync(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/compare-modal.php', ['compare' => $this->requests->compare($request->getRouteId() ?? 0)]));
    }

    /**
     * GET /partials/new-subtitles/strip/{id}, the strip of one row as Edit Subtitles shows it, which
     * the dialog draws again when its tree refreshes after a step, so the strip says what the file
     * holds now. The facts of a subtitle that changed are read here, because a Clean gives the
     * row a new version that nothing has read yet. A row that is gone draws nothing.
     */
    public function strip(Request $request): Response
    {
        return Response::html($this->strip->html($request->getRouteId() ?? 0, readMissing: true, walk: self::ids($request, 'walk'), missing: $request->getIntInput('missing')));
    }

    /**
     * GET /partials/new-subtitles/rows, the rows among `ids[]`, each in its place, those that no
     * longer wait drawn as just checked or just ignored. A page draws the rows a mark or Ignore in
     * Edit Subtitles or in another tab named this way, at once and without drawing its whole list again, and reads no
     * subtitle, so the line above the list stays as it is.
     */
    public function rows(Request $request): Response
    {
        $ids = self::ids($request, 'ids');
        if ($ids === []) {
            return Response::html('');
        }
        $rows = array_map(static fn(NewSubtitlePageRow $row): NewSubtitlePageRow => $row->isWaiting() ? $row : $row->withJustMarked(), $this->page->rowsByIds($ids));
        $drawn = array_map(static fn(NewSubtitlePageRow $row): int => $row->listing->id, $rows);

        return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', ['rows' => $rows, 'unread' => 0, 'withNotice' => false, 'gone' => array_values(array_diff($ids, $drawn))]));
    }

    /**
     * POST /ui/new-subtitles/selection, what the bar of a selection says: how many subtitles it
     * holds, and how many of them are files and tracks, as JSON.
     */
    public function selection(Request $request): Response
    {
        return Response::json($this->page->selectionCounts(NewSubtitlesSelection::fromRequest($request)));
    }

    /**
     * POST /ui/new-subtitles/counts, the counts of the status menu under the toolbar's filters,
     * as JSON, which an open page asks for after a change so its menu follows a mark, an ignore,
     * and a change made in another tab.
     *
     * With `since`, the time the list was drawn as its `data-drawn-at` holds it, and `shown[]`,
     * the rows the page shows, the answer adds `arrived`, how many subtitles that wait and match
     * the filters were listed since and are not shown, which a page that holds a selection says
     * above its list, because it is not drawn again while it holds one, and `arrivedHere`, how
     * many of them land on the page `page` names, which a drawing of that page shows.
     */
    public function counts(Request $request): Response
    {
        $query = NewSubtitlesQuery::fromRequest($request);
        $counts = $this->page->statusCounts($query);
        $since = $request->getStringInput('since');
        if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $since) === 1 && DbClock::parse($since) !== null) {
            $shown = self::ids($request, 'shown');
            $counts['arrived'] = $this->page->arrivedSince($query, $since, $shown);
            $counts['arrivedHere'] = $this->page->arrivedOnPage($query, $since, $shown);
        }

        return Response::json($counts);
    }

    /**
     * POST /ui/new-subtitles/trash-dialog, the address of the Delete dialog for the subtitle files
     * of a selection, as JSON. It trashes nothing itself, because the dialog does. A track inside a
     * video stays in its video, so it is left out.
     */
    public function trash(Request $request): Response
    {
        $files = $this->page->trashFileIds(NewSubtitlesSelection::fromRequest($request));
        if ($files === []) {
            return Response::json(['url' => '', 'message' => 'The selection holds no subtitle file, and a track inside a video stays in its video.']);
        }

        return Response::json(['url' => '/partials/ctx-dialog/trash?' . http_build_query(['files' => $files, 'library_ids' => '__all__', 'files_locked' => '1'], '', '&', PHP_QUERY_RFC3986)]);
    }

    /**
     * POST /ui/new-subtitles/facts, which reads the subtitles among `ids[]` that were not read
     * yet and answers their rows, each in its place, and leaves the line above the list as it is,
     * because the read is no action and the line an action or Show Them wrote is still true. It
     * asks no subtitle manager, and the rows whose history is not stored are read in the
     * background, as {@see NewSubtitleRows::readMissing()} says.
     */
    public function facts(Request $request): Response
    {
        // Released before the files are read, which takes seconds for a batch of long subtitles.
        // This is a POST, so the kernel's own release, which covers GET and HEAD only, does not
        // cover it, and holding the lock would stall every other request from the same browser,
        // in every tab, behind a request the page sends by itself. Nothing after this point
        // touches the session.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $ids = self::ids($request, 'ids');
        if ($ids === []) {
            return Response::html('');
        }

        return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', [
            'rows' => $this->page->rowsByIds($ids, readMissing: true),
            'unread' => 0,
            'withNotice' => false,
        ]));
    }

    /**
     * Starts Mark New Subtitles as Checked for a Select All Shown too large to mark inside the
     * request, and answers at once with a line the page follows to the run's end, when it draws
     * the list again and says how many subtitles were marked.
     */
    private function markInATask(NewSubtitlesQuery $matching, int $size): Response
    {
        $launched = $this->markTask->launch($matching);
        if ($launched->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($launched)), 500);
        }

        return Response::html($this->viewRenderer->render('partials/new-subtitles-marked.php', [
            'rows' => [],
            'unread' => 0,
            'notice' => InlineStatus::html(
                NameMark::fromStars('*Mark as Checked* runs as a task for ') . CountFormatter::withNoun($size, 'subtitle', 'subtitles') . NameMark::fromStars(', because that is more than it marks at once. The list is drawn again when the task ends, and the *Task Monitor* shows how far it is.'),
                StatusTone::Neutral,
                attributes: ['data-new-subtitles-job' => (string) $launched->getValue()],
            ),
        ]));
    }

    /** The line the bar's Mark as Checked shows, in the words Ignore's line uses. */
    public static function markedLine(int $marked): string
    {
        return InlineStatus::html(
            CountFormatter::withNoun($marked, 'subtitle is', 'subtitles are') . NameMark::fromStars(' marked as checked, and *New Subtitles* lists ') . ($marked === 1 ? 'it' : 'them') . NameMark::fromStars(' on *Checked*.'),
            StatusTone::Success,
        );
    }

    private function contentResponse(NewSubtitlesQuery $query, string $notice): Response
    {
        $model = $this->page->page($query);

        return Response::html($this->viewRenderer->render('partials/new-subtitles-content.php', [
            'subtitles' => $model,
            'query' => $query->withPage($model['page']),
            'notice' => $notice,
        ]));
    }

    /**
     * The answer of Checked or Ignore in the strip: the strip of the next row of the walk that
     * waits, or of the marked row with what was done when none is left, and the events that make
     * the page draw the marked row and the dialog show the next subtitle or close.
     */
    private function walkOn(Request $request, int $id, bool $checked, string $done): Response
    {
        $walk = self::ids($request, 'walk');
        $walk = in_array($id, $walk, true) ? $walk : [$id, ...$walk];
        $next = $this->strip->next($walk, $id);
        $trigger = Json::encodeValue([
            self::CHANGED_EVENT => $checked ? ['checked' => [$id]] : ['ignored' => [$id]],
            self::WALK_EVENT => ['marked' => $id, 'checked' => $checked, 'next' => $next],
        ]);

        $missing = $request->getIntInput('missing');

        return Response::html($next > 0 ? $this->strip->html($next, walk: $walk, missing: $missing) : $this->strip->html($id, $done, walk: $walk, missing: $missing))
            ->withHeader('HX-Trigger', $trigger ?? self::CHANGED_EVENT);
    }

    /** @return list<int> */
    private static function ids(Request $request, string $name): array
    {
        $ids = $request->getInputParam($name, []);

        return array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): int => Cast::toInt($id, 0), is_array($ids) ? $ids : [$ids]),
            static fn(int $id): bool => $id > 0,
        )));
    }
}
