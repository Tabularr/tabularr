<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\FolderEventsPresenter;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Repositories\FolderEventsRepository;
use App\Web\Services\FolderEvents\FolderEventGroup;
use App\Web\Services\FolderEvents\FolderEventGroups;
use App\Web\Services\FolderEvents\FolderEventScope;
use App\Web\Services\FolderEvents\FolderEventsReader;
use App\Web\Templating\ViewRenderer;

/** The Events tab of the folder history: its pages of groups and the files of one group. */
final class FolderEventsController
{
    public function __construct(
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly MediaHistoryPresenter $mediaHistoryPresenter,
        private readonly LibraryRepository $libraryRepository,
        private readonly FolderEventsRepository $folderEventsRepository,
        private readonly FolderEventsReader $folderEventsReader,
        private readonly FolderEventsPresenter $folderEventsPresenter,
        private readonly TaskLogRepository $taskLogRepository,
    ) {}

    /**
     * One page of groups, newest first. `before` and `key` name the last group shown, so a page
     * starts at the same place however many events have arrived since.
     */
    public function events(Request $request): Response
    {
        $read = $this->read($request);
        if ($read instanceof Response) {
            return $read;
        }
        [$scope, $groups] = $read;
        $key = $request->getStringQuery('key', '');
        if ($key !== '') {
            $groups = FolderEventGroups::after($groups, $request->getIntQuery('before', 0), $key);
        }
        $page = array_slice($groups, 0, SettingsRegistry::FOLDER_EVENTS_PAGE_GROUPS);
        $jobIds = array_values(array_unique(array_filter(array_map(static fn(FolderEventGroup $group): int => $group->jobId() ?? 0, $page), static fn(int $id): bool => $id > 0)));
        // A failed read of the logs leaves the links out, and the events still show.
        $logs = $this->taskLogRepository->jobIdsWithLogs($jobIds)->log($this->resultHandler, __METHOD__);
        $last = $page[count($page) - 1] ?? null;

        return Response::html($this->viewRenderer->render('partials/history-folder-events.php', [
            'path'        => $scope->path,
            'rows'        => $this->folderEventsPresenter->rows($page, $scope, $logs->isSuccess() ? array_values($logs->getValue()) : []),
            'shown_date'  => $request->getStringQuery('date', ''),
            'next_before' => $last?->lastAt() ?? 0,
            'next_key'    => $last !== null && count($groups) > count($page) ? $last->key() : '',
            'is_first'    => $key === '',
        ]));
    }

    /** The files of one group, a page at a time. */
    public function files(Request $request): Response
    {
        $read = $this->read($request);
        if ($read instanceof Response) {
            return $read;
        }
        [$scope, $groups] = $read;
        $key = $request->getStringQuery('key', '');
        foreach ($groups as $group) {
            if ($group->key() !== $key) {
                continue;
            }
            $offset = max(0, $request->getIntQuery('offset', 0));
            $events = array_slice($group->events, $offset, SettingsRegistry::FOLDER_EVENTS_FILE_PAGE);
            $next = $offset + count($events);

            return Response::html($this->viewRenderer->render('partials/history-folder-event-files.php', [
                'path'        => $scope->path,
                'key'         => $key,
                'lines'       => $this->folderEventsPresenter->lines($events, $scope),
                'next_offset' => $next < count($group->events) ? $next : 0,
                'remaining'   => count($group->events) - $next,
            ]));
        }

        return Response::html($this->mediaHistoryPresenter->renderHistoryError('These events are no longer recorded.'), 404);
    }

    /** @return array{FolderEventScope, list<FolderEventGroup>}|Response */
    private function read(Request $request): array|Response
    {
        $path = PathNormalizer::normalize(rawurldecode($request->getStringQuery('path', '')));
        if ($path === '') {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError('Folder path is required.'), 400);
        }
        $libraryPaths = $this->libraryRepository->listPathStrings(null, includeWorkFolders: true)->log($this->resultHandler, __METHOD__);
        if (!PathGuard::isAllowed($path, $libraryPaths->isSuccess() ? $libraryPaths->getValue() : [])) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError('Path is outside any configured library.'), 403);
        }
        $scope = $this->folderEventsRepository->scopeOf($path)->log($this->resultHandler, __METHOD__);
        if ($scope->isFailure()) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError(ReaderMessage::of($scope)), 500);
        }
        $folder = $scope->getValue();
        if ($folder === null) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError('Only a title folder or a season folder has events.'), 404);
        }
        $groups = $this->folderEventsReader->groups($folder)->log($this->resultHandler, __METHOD__);
        if ($groups->isFailure()) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError(ReaderMessage::of($groups)), 500);
        }

        return [$folder, $groups->getValue()];
    }
}
