<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Config\TitleTagViews;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Query\TagPageSummaryQuery;
use App\Web\Query\TagViewQuery;
use App\Web\Templating\ViewRenderer;

/**
 * The pane of the Title Tags page as HTML, which the nav loads and every action taken on a
 * pane answers with.
 *
 * The request's `view`, `sort`, `dir`, `q`, `page`, `per`, `state` and `app` pick the rows,
 * from the query of a GET or the body of an action. An action's outcome shows above the
 * rows. A tag view and a connection's view also carry each tag's workspace, which the row menu
 * offers and words.
 */
final readonly class TagPaneIsland
{
    public function __construct(
        private TagPageSummaryQuery $summaryQuery,
        private TagViewQuery $viewQuery,
        private TagSyncSettingsService $settingsService,
        private UiPresetRepository $presets,
        private TagAppsIsland $appsIsland,
        private ViewRenderer $viewRenderer,
        private ResultHandler $resultHandler,
        private IncludedTagSets $tagSets,
    ) {}

    /**
     * The pane as a response. An htmx request also replaces the page URL, so a reload lands on
     * the same view, sort, search and page.
     *
     * @param bool $afterAction the pane answers an action that succeeded, which clears the selection
     */
    public function response(Request $request, string $notice = '', bool $noticeIsError = false, bool $afterAction = false): Response
    {
        [$html, $query] = $this->render($request, $notice, $noticeIsError, $afterAction);
        $response = Response::html($html);

        return $request->isHtmx() ? $response->withHeader('HX-Replace-Url', self::pageUrl($query)) : $response;
    }

    /**
     * The pane an action was taken on with its outcome, and the nav and the cards out of
     * band, so their counts follow in the same response.
     *
     * @param bool $afterAction the pane answers a selection action, which clears the selection
     */
    public function answer(Request $request, string $notice, bool $closeDialog = false, bool $noticeIsError = false, bool $afterAction = false): Response
    {
        [$html, $query] = $this->render($request, $notice, $noticeIsError, $afterAction);
        $summary = $this->summaryQuery->summary()->log($this->resultHandler, __METHOD__);
        if ($summary->isSuccess()) {
            $html .= $this->viewRenderer->render('partials/settings/tags/nav.php', [
                'summary' => $summary->getValue(),
                'activeView' => $query['view'],
                'outOfBand' => true,
            ]);
        }

        return Response::html($html . $this->appsIsland->html(closeDialog: $closeDialog, outOfBand: true))
            ->withHeader('HX-Replace-Url', self::pageUrl($query));
    }

    /**
     * The pane the request's `view` names, or the error that stopped it, as HTML, with the
     * state it was rendered in.
     *
     * @return array{string, array<string, string>}
     */
    public function render(Request $request, string $notice = '', bool $noticeIsError = false, bool $afterAction = false): array
    {
        $query = self::query($request);
        $view = $query['view'];
        // A group deleted since the pane was drawn, by Delete Group in this tab or in another,
        // gave its tags to Ungrouped, so the pane shows Ungrouped from its first page rather than
        // an empty view of a group that is gone, and the page address follows.
        if (str_starts_with($view, 'group:') && !$this->groupExists((int) substr($view, 6))) {
            $view = 'ungrouped';
            $query = ['view' => $view] + array_diff_key($query, ['view' => true, 'page' => true]);
        }
        $sort = $query['sort'] ?? '';
        $dir = $query['dir'] ?? '';
        $q = $query['q'] ?? '';
        $page = (int) ($query['page'] ?? 1);
        $per = (int) ($query['per'] ?? SettingsRegistry::TITLE_TAG_VIEW_PAGE_SIZE);
        $state = $query['state'] ?? 'imported';
        $data = [
            'view' => $view,
            'sort' => $sort,
            'dir' => $dir,
            'q' => $q,
            'state' => $state,
            'query' => $query,
            'notice' => $notice,
            'noticeIsError' => $noticeIsError,
            'afterAction' => $afterAction,
        ];

        if ($view === 'sets') {
            return [$this->setsPane($data), $query];
        }
        if (str_starts_with($view, 'app:')) {
            $connectionId = (int) substr($view, 4);
            $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
            if ($connection->isFailure()) {
                return [$this->error($view, ReaderMessage::of($connection)), $query];
            }
            $defaultSort = ['titles', 'desc'];
            [$sort, $dir] = [$sort ?: $defaultSort[0], $dir ?: $defaultSort[1]];
            $fetch = fn(int $at): Result => $this->viewQuery->app($connectionId, $state, $sort, $dir, $q, $at, $per);
            $data += ['kind' => 'app', 'connection' => $connection->getValue()] + $this->tagMenuData();
        } elseif ($view === 'review') {
            $defaultSort = ['titles', 'desc'];
            [$sort, $dir] = [$sort ?: $defaultSort[0], $dir ?: $defaultSort[1]];
            $app = (int) ($query['app'] ?? 0);
            $fetch = fn(int $at): Result => $this->viewQuery->review($sort, $dir, $q, $at, $per, $app > 0 ? $app : null);
            $data += ['kind' => 'review'];
        } elseif ($view === 'unlinked') {
            $defaultSort = ['remote', 'asc'];
            [$sort, $dir] = [$sort ?: $defaultSort[0], $dir ?: $defaultSort[1]];
            $fetch = fn(int $at): Result => $this->viewQuery->unlinked($sort, $dir, $q, $at, $per);
            $data += ['kind' => 'unlinked'];
        } elseif ($view === 'rules' || $view === 'policies') {
            $defaultSort = ['name', 'asc'];
            [$sort, $dir] = [$sort ?: $defaultSort[0], $dir ?: $defaultSort[1]];
            $fetch = fn(int $at): Result => $this->viewQuery->definitions($view, $sort, $dir, $q, $at, $per);
            $data += ['kind' => 'definitions'];
        } else {
            $defaultSort = [self::defaultTagSort($view), self::defaultTagDir($view)];
            [$sort, $dir] = [$sort ?: $defaultSort[0], $dir ?: $defaultSort[1]];
            $fetch = fn(int $at): Result => $this->viewQuery->tags($view, $sort, $dir, $q, $at, $per);
            $data += ['kind' => 'tags'] + $this->tagMenuData();
        }
        $rows = $fetch($page)->log($this->resultHandler, __METHOD__);
        // A page past the end, such as the last page after its rows were archived, shows the
        // last page instead.
        if ($rows->isSuccess() && $rows->getValue()->rows === [] && $page > 1 && $rows->getValue()->total > 0) {
            $page = (int) ceil($rows->getValue()->total / max(1, $rows->getValue()->per));
            $rows = $fetch($page)->log($this->resultHandler, __METHOD__);
            $data['query'] = array_diff_key($query, ['page' => true]) + ($page > 1 ? ['page' => (string) $page] : []);
        }
        if ($rows->isFailure()) {
            return [$this->error($view, ReaderMessage::of($rows)), $query];
        }
        // The pane's header reads the counts alone, so it runs no review preview.
        $summary = $this->summaryQuery->summary(countReview: false)->log($this->resultHandler, __METHOD__);
        if ($summary->isFailure()) {
            return [$this->error($view, ReaderMessage::of($summary)), $data['query']];
        }

        $groupJoinFilters = [];
        foreach ($summary->getValue()->groups as $group) {
            if ($view !== 'group:' . $group->id) {
                continue;
            }
            $filters = TagGroupService::joinFilters($group)->log($this->resultHandler, __METHOD__);
            $groupJoinFilters[$group->id] = $filters->isSuccess() ? $filters->getValue() : [];
        }
        return [$this->viewRenderer->render('partials/settings/tags/pane.php', $data + [
            'groupJoinFilters' => $groupJoinFilters,
            'activeSort' => $sort,
            'activeDir' => strtolower($dir) === 'asc' ? 'asc' : 'desc',
            'sortChanged' => $sort !== $defaultSort[0] || strtolower($dir) !== strtolower($defaultSort[1]),
            'rows' => $rows->getValue(),
            'summary' => $summary->getValue(),
        ]), $data['query']];
    }

    /** Whether the group exists, which a summary that cannot be read answers yes to, so the pane stays on its view. */
    private function groupExists(int $id): bool
    {
        $summary = $this->summaryQuery->summary(countReview: false)->log($this->resultHandler, __METHOD__);
        if ($summary->isFailure()) {
            return true;
        }
        foreach ($summary->getValue()->groups as $group) {
            if ($group->id === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The pane's state as its links carry it: the view always, and every other key only
     * when it differs from what the view opens with.
     *
     * A GET carries the state in its query and an action in its body, and the input
     * accessors read either.
     *
     * @return array<string, string>
     */
    public static function query(Request $request): array
    {
        $query = ['view' => self::viewOf($request)];
        foreach (['sort', 'dir', 'q'] as $key) {
            $value = trim($request->getStringInput($key));
            if ($value !== '') {
                $query[$key] = $value;
            }
        }
        $state = $request->getStringInput('state', 'imported');
        if ($state !== '' && $state !== 'imported') {
            $query['state'] = $state;
        }
        $app = $request->getIntInput('app');
        if ($app > 0) {
            $query['app'] = (string) $app;
        }
        $page = $request->getIntInput('page', 1);
        if ($page > 1) {
            $query['page'] = (string) $page;
        }
        $per = $request->getIntInput('per', SettingsRegistry::TITLE_TAG_VIEW_PAGE_SIZE);
        if ($per > 0 && $per !== SettingsRegistry::TITLE_TAG_VIEW_PAGE_SIZE) {
            $query['per'] = (string) $per;
        }

        return $query;
    }

    /**
     * The view a request opens: the one it names, else the one that holds the control a settings
     * search link names, so the link lands where the control is, else All tags.
     */
    public static function viewOf(Request $request): string
    {
        $view = $request->getStringInput('view');
        if ($view !== '') {
            return $view;
        }
        return TitleTagViews::viewOfKey($request->getStringInput('setting')) ?? 'all';
    }

    /** @param array<string, string> $query */
    public static function pageUrl(array $query): string
    {
        return '/settings/tags?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** The column a tag view sorts by when the request names none. */
    public static function defaultTagSort(string $view): string
    {
        return 'tag';
    }

    /** The direction a tag view sorts in when the request names none. */
    public static function defaultTagDir(string $view): string
    {
        return 'asc';
    }

    /**
     * Each tag's workspace, keyed by tag key, for the row menu of a tag view and of a
     * connection's Imported list. A failure leaves the menu
     * without it rather than the pane without rows.
     *
     * @return array{workspaces: array<string, UiPreset>}
     */
    private function tagMenuData(): array
    {
        $workspaces = [];
        $saved = $this->presets->getTagWorkspaces()->log($this->resultHandler, __METHOD__);
        foreach ($saved->isSuccess() ? $saved->getValue() : [] as $workspace) {
            $tagKey = $workspace->config['tag_key'] ?? null;
            if (is_string($tagKey) && $tagKey !== '') {
                $workspaces[$tagKey] = $workspace;
            }
        }

        return ['workspaces' => $workspaces];
    }

    /**
     * The Tag Sets view, which draws itself in the browser from the sets that come with the app.
     *
     * @param array<string, mixed> $data
     */
    private function setsPane(array $data): string
    {
        $included = $this->tagSets->list()->log($this->resultHandler, __METHOD__);
        $sets = array_map(static fn(array $set): array => [
            'id' => $set['id'],
            'name' => $set['name'],
            'category' => $set['category'],
            'description' => $set['description'],
            'keywords' => $set['keywords'],
        ], $included->isSuccess() ? $included->getValue() : []);

        return $this->viewRenderer->render('partials/settings/tags/pane.php', $data + [
            'kind' => 'sets',
            'includedSets' => $sets,
            'includedError' => $included->isFailure() ? ReaderMessage::of($included) : '',
        ]);
    }

    private function error(string $view, string $message): string
    {
        return $this->viewRenderer->render('partials/settings/tags/pane.php', [
            'view' => $view,
            'kind' => 'error',
            'error' => $message,
            'summary' => null,
        ]);
    }
}
