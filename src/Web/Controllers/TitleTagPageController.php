<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TitleTagService;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\TagAppsIsland;
use App\Web\Presenters\TagConfirm;
use App\Web\Presenters\TagLinkDirections;
use App\Web\Presenters\TagPaneIsland;
use App\Web\Presenters\TagReviewNotice;
use App\Web\Query\TagPageSummaryQuery;
use App\Web\Query\TagViewQuery;
use App\Web\Security\CsrfService;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Templating\ViewRenderer;

/**
 * The Title Tags page: its app cards, its left nav and the pane the nav selects.
 *
 * Each of the three is an island the page renders inline and refetches on its own. The pane
 * route takes `view`, `sort`, `dir`, `q`, `page`, `per` and, for an app, `state`, and
 * renders the rows {@see TagViewQuery} reads for them, and To review takes `app`. A selection
 * action posts the same keys and answers with the pane it was taken on. A card's mode control
 * and its sync settings belong to {@see TitleTagSyncController}.
 *
 * A review, unlink or restore also answers with the nav and the cards out of band, because
 * it changes an app's link count and the waiting count, so one round trip updates all three.
 */
final class TitleTagPageController
{
    /** The event that refreshes the nav and the pane after a card changes a connection's sync. */
    public const string SYNC_CHANGED_EVENT = 'ttag-sync-changed';

    /** The event that refreshes the nav after a selection action, which answers with the pane itself. */
    public const string TAGS_CHANGED_EVENT = 'ttag-tags-changed';

    public function __construct(
        private readonly TagPageSummaryQuery $summaryQuery,
        private readonly TagViewQuery $viewQuery,
        private readonly TagSyncSettingsService $settingsService,
        private readonly TaskHandler $taskHandler,
        private readonly TagAppsIsland $appsIsland,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MercureSettings $mercureSettings,
        private readonly FilterVocabularyProvider $filterVocabularyProvider,
        private readonly TagGroupService $groupService,
        private readonly TitleTagService $titleTagService,
        private readonly TagReviewService $reviewService,
        private readonly MercurePublisher $mercurePublisher,
        private readonly TagPaneIsland $pane,
        private readonly TagLinkService $linkService,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /** GET /settings/tags */
    public function index(Request $request): Response
    {
        $summary = $this->summaryQuery->summary()->log($this->resultHandler, __METHOD__);
        $content = $this->viewRenderer->render('pages/settings/tags.php', [
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'summary' => $summary->isSuccess() ? $summary->getValue() : null,
            'summaryError' => $summary->isFailure() ? ReaderMessage::of($summary) : '',
            'paneHtml' => $this->pane->render($request)[0],
            'activeView' => TagPaneIsland::viewOf($request),
            'filterVocabulary' => [
                'catalog' => $this->filterVocabularyProvider->catalog(),
                'lookupData' => $this->filterVocabularyProvider->lookupData(),
            ],
        ]);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle' => 'Title Tags',
            'activeNav' => 'title-tags',
            'contentHtml' => $content,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([
                MercureTopics::tasks(),
                MercureTopics::mem(),
                MercureTopics::titleTags(),
            ]),
        ]);

        return Response::html($html);
    }

    /** GET /partials/tags/apps */
    public function apps(Request $request): Response
    {
        return $this->renderApps();
    }

    /** GET /partials/tags/nav */
    public function nav(Request $request): Response
    {
        $summary = $this->summaryQuery->summary()->log($this->resultHandler, __METHOD__);
        if ($summary->isFailure()) {
            return Response::html($this->error('Could not load the tag views. ' . ReaderMessage::of($summary)));
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/nav.php', [
            'summary' => $summary->getValue(),
        ]));
    }

    /**
     * GET /partials/tags/view
     *
     * The page URL follows the pane, so a reload lands on the same view, sort, search and page.
     */
    public function view(Request $request): Response
    {
        return $this->pane->response($request);
    }

    /**
     * POST /ui/tags/groups/assign
     *
     * Sets the group of the selected tags, or clears it when `group_id` is empty.
     */
    public function assignGroup(Request $request): Response
    {
        $groupId = $request->getIntInput('group_id');
        $groupId = $groupId > 0 ? $groupId : null;
        $result = $this->groupService->setGroup(self::tagIds($request), $groupId)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->selectionResponse($request, $result);
        }

        $groupName = 'no group';
        if ($groupId !== null) {
            $group = $this->groupService->findById($groupId)->log($this->resultHandler, __METHOD__);
            $groupName = $group->isSuccess() && $group->getValue() !== null ? $group->getValue()->name : 'the group';
        }
        $changed = $result->getValue();
        // A tag dragged onto its own group was never checked, so the answer counts the tags sent.
        $sent = count(self::tagIds($request));
        $message = match ($changed) {
            0 => $sent === 1
                ? sprintf('The tag was already in %s.', $groupName)
                : sprintf('The %s tags were already in %s.', CountFormatter::format($sent), $groupName),
            1 => sprintf('1 tag is now in %s.', $groupName),
            default => sprintf('%s tags are now in %s.', CountFormatter::format($changed), $groupName),
        };

        return $this->selectionResponse($request, Result::successWithInt($changed, $message, $changed > 0 ? LogLevel::Info : LogLevel::Debug));
    }

    /** Opens the appearance editor for the tags selected in one table pane. */
    public function appearanceDialog(Request $request): Response
    {
        $ids = self::tagIds($request);
        if ($ids === []) {
            return Response::html(StatusCallout::error('Choose at least one tag.'));
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/appearance-dialog.php', [
            'tagIds' => $ids,
            'colorAction' => 'keep',
            'iconAction' => 'keep',
            'panelAction' => 'keep',
            'color' => '',
            'icon' => '',
            'error' => '',
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]));
    }

    /** Saves independent color, icon and media panel choices for the selected tags. */
    public function setAppearance(Request $request): Response
    {
        $ids = self::tagIds($request);
        $colorAction = $request->getStringInput('color_action');
        $iconAction = $request->getStringInput('icon_action');
        $panelAction = $request->getStringInput('panel_action', 'keep');
        $color = $request->getStringInput('color');
        $icon = $request->getStringInput('icon');
        $result = $this->titleTagService->setAppearanceMany($ids, $colorAction, $color, $iconAction, $icon, $panelAction)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/appearance-dialog.php', [
                'tagIds' => $ids,
                'colorAction' => $colorAction,
                'iconAction' => $iconAction,
                'panelAction' => $panelAction,
                'color' => $color,
                'icon' => $icon,
                'error' => ReaderMessage::of($result),
                'csrfToken' => $this->csrfService->ensureSessionToken(),
            ]))->withHeader('HX-Retarget', '#ctx-dialog-anchor')->withHeader('HX-Reswap', 'innerHTML');
        }

        $answer = $this->selectionResponse($request, $result);
        $response = Response::html($answer->getBody() . '<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>');
        foreach ($answer->getHeaders() as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        return $response;
    }

    /**
     * POST /ui/tags/links/direction-many
     *
     * Sets Pull or Both Ways on the links selected on one connection's Imported list, from its
     * selection bar or a row's menu, and says which links changed.
     */
    public function setLinkDirections(Request $request): Response
    {
        $connectionId = $request->getIntInput('connection_id');
        if ($request->getStringInput('view') !== 'app:' . $connectionId
            || !in_array($request->getStringInput('state', 'imported'), ['imported', 'all'], true)) {
            return $this->selectionResponse($request, Result::invalidArgumentFailure('Choose links from the Imported list of one connection.'));
        }
        $mappingIds = self::selectedIds($request, 'mapping_ids');
        $direction = $request->getStringInput('direction');
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return $this->selectionResponse($request, $connection);
        }
        // Read before the change, so a single link is named by the connection's tag it links.
        $links = $mappingIds === [] ? null : $this->viewQuery->importedLinks($connectionId, $mappingIds)->log($this->resultHandler, __METHOD__);
        $result = $this->linkService->setDirectionsForConnection($connectionId, $mappingIds, $direction)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->selectionResponse($request, $result);
        }
        $rows = $links !== null && $links->isSuccess() ? $links->getValue()['rows'] : [];
        $changed = $result->getValue();
        $notice = TagLinkDirections::changedNotice(
            $changed,
            count($mappingIds) === 1 && count($rows) === 1 ? $rows[0]->remoteName : null,
            $direction,
            $connection->getValue()->name,
        );

        return $this->selectionResponse($request, Result::successWithInt($changed, $notice, $changed > 0 ? LogLevel::Info : LogLevel::Debug));
    }

    /**
     * POST /ui/tags/archive-many
     *
     * Archives the selected tags, or restores them when `archived` is 0, as the Archived
     * view's Restore does for one tag.
     */
    public function setArchived(Request $request): Response
    {
        $result = $this->titleTagService->setArchivedMany(self::tagIds($request), $request->getBoolInput('archived', true))
            ->log($this->resultHandler, __METHOD__);

        return $this->selectionResponse($request, $result);
    }

    /** Sets media panel visibility for the selected tags. */
    public function setPanelVisibility(Request $request): Response
    {
        $value = $request->getStringInput('show_in_media_panel');
        if (!in_array($value, ['0', '1'], true)) {
            return $this->selectionResponse($request, Result::invalidArgumentFailure('Choose Shown or Hidden for Media Panel.')
                ->log($this->resultHandler, __METHOD__));
        }
        $result = $this->titleTagService->setPanelVisibilityMany(self::tagIds($request), $value === '1')
            ->log($this->resultHandler, __METHOD__);

        return $this->selectionResponse($request, $result);
    }

    /** POST /ui/tags/sync/{connectionId}/run */
    public function runSync(Request $request): Response
    {
        $connectionId = $request->getIntRoute('connectionId');
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return $this->renderApps([$connectionId => ReaderMessage::of($connection)]);
        }
        $launched = $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(SyncTitleTagsSystemTask::class),
            'trigger_source' => 'manual',
            'options' => ['connection_ids' => [$connectionId]],
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launched->isFailureOrNoOp()) {
            return $this->renderApps([$connectionId => ReaderMessage::of($launched)]);
        }

        return $this->renderApps([], [$connectionId => 'Sync queued']);
    }

    /**
     * GET /ui/tags/unlink-preview, the Unlink confirm of one app tag as `app/confirm` options.
     * It says what goes and what stays before the link is removed.
     */
    public function unlinkPreview(Request $request): Response
    {
        $connectionId = $request->getIntInput('connection_id');
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($connection)], 404);
        }
        // The links selected on the Imported list, which one confirm asks about together.
        $mappingIds = self::selectedIds($request, 'mapping_ids');
        if ($mappingIds !== []) {
            $links = $this->viewQuery->importedLinks($connectionId, $mappingIds)->log($this->resultHandler, __METHOD__);
            if ($links->isFailure()) {
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($links)], 404);
            }
            ['rows' => $rows, 'assignments' => $assignments] = $links->getValue();

            return Response::json([
                'ok' => true,
                'confirm' => count($rows) === 1
                    ? TagConfirm::unlink($connection->getValue(), $rows[0], $assignments)
                    : TagConfirm::unlinkMany($connection->getValue(), $rows, $assignments),
            ]);
        }
        $link = $this->viewQuery->importedLink($connectionId, $request->getStringInput('remote_key'))->log($this->resultHandler, __METHOD__);
        if ($link->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($link)], 404);
        }

        return Response::json([
            'ok' => true,
            'confirm' => TagConfirm::unlink($connection->getValue(), $link->getValue()['row'], $link->getValue()['assignments']),
        ]);
    }

    /**
     * POST /ui/tags/links/unlink
     *
     * Removes the link and its pulled assignments and remembers the app tag as unlinked. A
     * refusal answers the pane with its reason.
     */
    public function unlink(Request $request): Response
    {
        // An unlink that clears the connection's tags sends the queued removals before it returns.
        self::releaseSessionLock();
        $connectionId = $request->getIntInput('connection_id');
        $mappingIds = self::selectedIds($request, 'mapping_ids');
        if ($mappingIds !== []) {
            return $this->unlinkSelected($request, $connectionId, $mappingIds);
        }
        $remoteKey = $request->getStringInput('remote_key');
        $unlinked = $this->reviewService->unlink($connectionId, $remoteKey, $request->getBoolInput('clear_remote'))
            ->log($this->resultHandler, __METHOD__);
        if ($unlinked->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($unlinked), true);
        }
        $this->publishCatalogChange(__METHOD__);

        return $this->pane->answer($request, ReaderMessage::of($unlinked), true);
    }

    /**
     * GET /partials/tags/review/link, the Link to dialog of one review row, rendered into
     * `#ctx-dialog-anchor`.
     */
    public function reviewLinkDialog(Request $request): Response
    {
        return Response::html($this->renderLinkDialog(
            $request->getIntInput('connection_id'),
            $request->getStringInput('remote_key'),
        ));
    }

    /**
     * POST /ui/tags/review
     *
     * `action` is `import` or `skip`, for the rows named `{connectionId}:{remoteKey}` in
     * `rows`, or with `all` for every row the pane's search and app filter list. An import
     * with `link_to_tag_id` links each row to that tag, which the Link to dialog posts.
     */
    public function review(Request $request): Response
    {
        self::releaseSessionLock();
        $query = TagPaneIsland::query($request);
        $linkTo = max(0, $request->getIntInput('link_to_tag_id'));
        $selection = $request->getBoolInput('all')
            ? $this->viewQuery->reviewSelection($query['q'] ?? '', isset($query['app']) ? (int) $query['app'] : null)
                ->log($this->resultHandler, __METHOD__)
            : null;
        if ($selection !== null && $selection->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($selection), true);
        }
        $rows = $selection?->getValue() ?? self::reviewRows($request->getInputParam('rows', []));
        if ($rows === []) {
            return $this->pane->response($request, 'No connection tag waits for review here.', true);
        }

        $action = $request->getStringInput('action');
        if ($action === 'skip') {
            $skipped = $this->reviewService->skip($rows)->log($this->resultHandler, __METHOD__);
            if ($skipped->isFailure()) {
                return $this->pane->response($request, ReaderMessage::of($skipped), true);
            }

            return $this->pane->answer($request, TagReviewNotice::skipped($skipped->getValue()));
        }
        if ($action !== 'import') {
            $this->logger->notice(sprintf('tag review refused action="%s"', $action), LogCategory::forClass(self::class));
            return $this->pane->response($request, 'Choose Import or Skip.', true);
        }

        $imported = $this->reviewService->import($rows, $linkTo > 0 ? $linkTo : null)->log($this->resultHandler, __METHOD__);
        if ($imported->isFailure()) {
            if ($linkTo > 0 && count($rows) === 1) {
                return Response::html($this->renderLinkDialog($rows[0]['connection_id'], $rows[0]['remote_key'], ReaderMessage::of($imported)))
                    ->withHeader('HX-Retarget', '#ctx-dialog-anchor')
                    ->withHeader('HX-Reswap', 'innerHTML');
            }

            return $this->pane->response($request, ReaderMessage::of($imported), true);
        }
        $this->publishCatalogChange(__METHOD__);

        return $this->pane->answer(
            $request,
            TagReviewNotice::imported($imported->getValue()['landings'], $imported->getValue()['added']),
            $linkTo > 0,
        );
    }

    /**
     * POST /ui/tags/skips/restore
     *
     * Brings one skipped app tag in by hand: a remembered skip is removed and the tag imports,
     * and a tag a filter leaves out imports while the filter stays as saved.
     */
    public function restoreSkip(Request $request): Response
    {
        self::releaseSessionLock();
        $restored = $this->reviewService->restore($request->getIntInput('connection_id'), $request->getStringInput('remote_key'))
            ->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($restored), true);
        }
        $this->publishCatalogChange(__METHOD__);

        return $this->pane->answer(
            $request,
            TagReviewNotice::imported($restored->getValue()['landings'], $restored->getValue()['added']),
        );
    }

    /** POST /ui/tags/skips/unblock: returns a saved block to the connection's normal sync flow. */
    public function unblockSkip(Request $request): Response
    {
        self::releaseSessionLock();
        $unblocked = $this->reviewService->unblock($request->getIntInput('connection_id'), $request->getStringInput('remote_key'))
            ->log($this->resultHandler, __METHOD__);
        if ($unblocked->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($unblocked), true);
        }
        $this->publishCatalogChange(__METHOD__);

        return $this->pane->answer($request, 'Import block removed. The next sync will handle this connection tag according to its settings.');
    }

    private function renderLinkDialog(int $connectionId, string $remoteKey, string $error = ''): string
    {
        $review = $this->reviewService->review($connectionId)->log($this->resultHandler, __METHOD__);
        $tags = $this->viewQuery->linkableTags()->log($this->resultHandler, __METHOD__);
        $item = null;
        foreach ($review->isSuccess() ? $review->getValue()->items : [] as $candidate) {
            if (mb_strtolower($candidate['row']->remoteKey) === mb_strtolower($remoteKey)) {
                $item = $candidate;
            }
        }
        $loadError = match (true) {
            $review->isFailure() => ReaderMessage::of($review),
            $tags->isFailure() => ReaderMessage::of($tags),
            $item === null => 'This connection tag no longer waits for review.',
            default => '',
        };

        return $this->viewRenderer->render('partials/settings/tags/review-link-dialog.php', [
            'connection' => $item['connection'] ?? null,
            'row' => $item['row'] ?? null,
            'tags' => $tags->isSuccess() ? $tags->getValue() : [],
            'loadError' => $loadError,
            'error' => $error,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]);
    }

    /**
     * Unlinks the links selected on one connection's Imported list one after another, as the
     * Unlink of one row does, and stops at the first that is refused. Clear Remote reaches only
     * the links that push, because the others put nothing in the connection to take off.
     *
     * @param list<int> $mappingIds
     */
    private function unlinkSelected(Request $request, int $connectionId, array $mappingIds): Response
    {
        $connection = $this->settingsService->connection($connectionId)->log($this->resultHandler, __METHOD__);
        $links = $this->viewQuery->importedLinks($connectionId, $mappingIds)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure() || $links->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($connection->isFailure() ? $connection : $links), true);
        }
        $clear = $request->getBoolInput('clear_remote');
        $unlinked = [];
        $refusal = '';
        foreach ($links->getValue()['rows'] as $row) {
            $pushes = in_array($row->direction, ['outbound', 'bidirectional'], true);
            $result = $this->reviewService->unlink($connectionId, $row->remoteKey, $clear && $pushes)->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $refusal = ReaderMessage::of($result);
                break;
            }
            $unlinked[] = $row->remoteName;
        }
        if ($unlinked !== []) {
            $this->publishCatalogChange(__METHOD__);
        }
        $name = $connection->getValue()->name;
        $done = match (true) {
            $unlinked === [] => '',
            count($unlinked) <= 3 => 'Unlinked ' . ListWords::joined($unlinked) . ' from ' . $name . '.',
            default => 'Unlinked ' . CountFormatter::format(count($unlinked)) . ' ' . ConnectionTypeCatalog::label($connection->getValue()->type)
                . ' ' . ConnectionTypeCatalog::tagNoun($connection->getValue()->type, count($unlinked)) . ' from ' . $name . '.',
        };
        if ($refusal !== '') {
            return $this->pane->answer($request, trim($done . ' ' . $refusal), true, true);
        }

        return $this->pane->answer($request, $done, true, afterAction: true);
    }

    private function publishCatalogChange(string $context): void
    {
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())
            ->log($this->resultHandler, $context);
    }

    /**
     * The review rows a form names as `{connectionId}:{remoteKey}`. A Plex label may hold a
     * colon, so only the first one splits.
     *
     * @return list<array{connection_id: int, remote_key: string}>
     */
    private static function reviewRows(mixed $rows): array
    {
        $selection = [];
        foreach (is_array($rows) ? $rows : [$rows] as $value) {
            $parts = explode(':', Cast::toString($value), 2);
            $connectionId = Cast::toInt($parts[0]);
            if ($connectionId > 0 && isset($parts[1]) && trim($parts[1]) !== '') {
                $selection[] = ['connection_id' => $connectionId, 'remote_key' => $parts[1]];
            }
        }

        return $selection;
    }

    private static function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * The app cards, with a refusal or a notice on the card it concerns.
     *
     * @param array<int, string> $errors connection id to the message its card shows
     * @param array<int, string> $notices connection id to a status its card shows
     */
    private function renderApps(array $errors = [], array $notices = []): Response
    {
        return Response::html($this->appsIsland->html($errors, $notices));
    }

    /**
     * The pane a selection action was taken on, with the action's outcome above its rows.
     *
     * A success clears the selection, refreshes the nav and tells other tabs. The page
     * header's tag count is swapped out of band, because archiving changes it.
     *
     * @param Result<int> $result
     */
    private function selectionResponse(Request $request, Result $result): Response
    {
        if ($result->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($result), true);
        }
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())
            ->log($this->resultHandler, __METHOD__);
        // A connection's pane counts its links in the nav and on its card, so its answer carries both.
        $answer = str_starts_with(TagPaneIsland::viewOf($request), 'app:')
            ? $this->pane->answer($request, ReaderMessage::of($result), afterAction: true)
            : $this->pane->response($request, ReaderMessage::of($result), false, true);

        return JsonResponseHeader::apply($answer, [self::TAGS_CHANGED_EVENT => null], $this->logger);
    }

    /** @return list<int> The selected tag ids a selection action posts as `tag_ids[]`. */
    private static function tagIds(Request $request): array
    {
        return self::selectedIds($request, 'tag_ids');
    }

    /** @return list<int> Positive selected ids from one form field. */
    private static function selectedIds(Request $request, string $field): array
    {
        return Cast::toUniquePositiveIntListFromScalarOrArray($request->getInputParam($field, []));
    }

    private function error(string $message): string
    {
        return StatusCallout::error($message);
    }
}
