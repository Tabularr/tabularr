<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\SavedWatchMark;
use App\MediaServer\WatchHistory\WatchDatabaseIdentityRepository;
use App\MediaServer\WatchHistory\WatchFileRepository;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistoryServers;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use App\Tasks\System\WatchHistorySaveSystemTask;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * The Watch History section of Settings, Backups: the saves, and the dialogs that save and restore.
 *
 * A dialog only starts a task. What a save holds about a person reaches the page through the dry
 * run's preview alone, and no route hands out a save's file.
 */
final class WatchHistoryController
{
    public function __construct(
        private readonly ViewRenderer $viewRenderer,
        private readonly WatchHistoryStore $store,
        private readonly WatchHistoryServers $servers,
        private readonly MediaServerWatchHistories $histories,
        private readonly ConnectionRegistry $connections,
        private readonly WatchFileRepository $files,
        private readonly WatchDatabaseIdentityRepository $databases,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** GET /partials/settings/watch-history, the table of saves. */
    public function table(Request $request): Response
    {
        return Response::html($this->renderTable(''));
    }

    /** GET /partials/settings/watch-history/save, the Save Watch History dialog's content. */
    public function saveDialog(Request $request): Response
    {
        $rows = $this->servers->rows()->log($this->resultHandler, __METHOD__);
        $definition = $this->taskRegistry->get($this->taskRegistry->keyFor(WatchHistorySaveSystemTask::class));

        return Response::html($this->viewRenderer->render('partials/settings/backups/watch-history-save-dialog.php', [
            'servers' => array_map(
                static fn(Connection $connection): string => ConnectionTypeCatalog::displayName($connection->name, $connection->type),
                $rows->isSuccess() ? $rows->getValue() : [],
            ),
            'keep' => Cast::toInt($definition?->getDefaultOptions()[WatchHistorySaveSystemTask::OPTION_KEEP] ?? 0),
            'unavailable' => $this->servers->unavailableReason(),
            'unreadable' => $rows->isFailure() ? ReaderMessage::of($rows) : '',
        ]));
    }

    /** GET /partials/settings/watch-history/accounts, the accounts of one media server, read from it now. */
    public function accounts(Request $request): Response
    {
        $rowId = $request->getIntQuery('connection');
        $chosen = $rowId > 0 ? $this->servers->ofRows([$rowId])->log($this->resultHandler, __METHOD__) : null;
        $connection = $chosen !== null && $chosen->isSuccess() ? $chosen->getValue()[0] ?? null : null;
        $history = $connection === null ? null : $this->histories->forType($connection->type);
        $accounts = $connection === null || $history === null
            ? null
            : $history->accounts($connection, $this->connections->buildConnectionBaseUrl($connection))->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/settings/backups/watch-history-accounts.php', [
            'every' => $rowId === 0,
            'accounts' => $accounts !== null && $accounts->isSuccess() ? $accounts->getValue() : null,
            'problem' => $accounts !== null && $accounts->isFailure() ? ReaderMessage::of($accounts) : ($chosen === null ? '' : ReaderMessage::of($chosen)),
            'service' => $connection === null ? '' : ConnectionTypeCatalog::label($connection->type),
        ]));
    }

    /** POST /ui/settings/watch-history/save starts Save Watch History. */
    public function save(Request $request): Response
    {
        $rowId = $request->getIntInput('connection');

        return $this->started($this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(WatchHistorySaveSystemTask::class),
            'trigger_source' => 'manual',
            'options'        => [
                WatchHistorySaveSystemTask::OPTION_CONNECTIONS => $rowId > 0 ? [$rowId] : [],
                WatchHistorySaveSystemTask::OPTION_ACCOUNTS => Cast::toNonEmptyStringList($request->getBodyParam('account_ids')),
                WatchHistorySaveSystemTask::OPTION_KEEP => max(0, $request->getIntInput('keep')),
            ],
        ])->log($this->resultHandler, __METHOD__));
    }

    /** GET /partials/settings/watch-history/{name}/restore, the Restore Watch History dialog's content. */
    public function restoreDialog(Request $request): Response
    {
        $save = $this->store->find($request->getStringRoute('name'));
        if ($save === null) {
            return $this->gone($request);
        }
        $connection = $this->servers->find($save->connectionKey);
        // The titles of a save are numbers of the database it was made from, and name other titles in another one.
        $sameDatabase = $this->databases->holds($save->database)->log($this->resultHandler, __METHOD__);
        $numbered = $sameDatabase->isSuccess() && $sameDatabase->getValue() === true;

        return Response::html($this->viewRenderer->render('partials/settings/backups/watch-history-restore-dialog.php', [
            'save' => $save,
            'service' => ConnectionTypeCatalog::label($save->service),
            'titles' => $numbered ? $this->titles($save) : [],
            'otherDatabase' => $numbered ? '' : WatchHistoryRestorer::OTHER_DATABASE,
            'refusal' => $this->restoreRefusal($save),
            'connected' => $connection !== null && $connection->enabled,
            'keepsDates' => $this->histories->forType($save->service)?->keepsDates() ?? false,
            'preview' => null,
        ]));
    }

    /** POST /ui/settings/watch-history/{name}/restore starts Restore Watch History, or its dry run. */
    public function restore(Request $request): Response
    {
        return $this->started($this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(WatchHistoryRestoreSystemTask::class),
            'trigger_source' => 'manual',
            'options'        => [
                WatchHistoryRestoreSystemTask::OPTION_SAVE => $request->getStringRoute('name'),
                WatchHistoryRestoreSystemTask::OPTION_ACCOUNTS => Cast::toNonEmptyStringList($request->getBodyParam('account_ids')),
                WatchHistoryRestoreSystemTask::OPTION_TITLES => Cast::toUniquePositiveIntList($request->getBodyParam('title_ids')),
                WatchHistoryRestoreSystemTask::OPTION_CLEAR => $request->getBoolInput('clear'),
                WatchHistoryRestoreSystemTask::OPTION_DRY_RUN => $request->getBoolInput('dry_run'),
            ],
        ])->log($this->resultHandler, __METHOD__));
    }

    /** GET /partials/settings/watch-history/{name}/preview, what the dry run of this job found. */
    public function preview(Request $request): Response
    {
        $save = $this->store->find($request->getStringRoute('name'));
        if ($save === null) {
            return $this->gone($request);
        }
        $found = $this->store->preview($save);
        $preview = $found !== null && $found->jobId === $request->getIntQuery('job') ? $found : null;
        $html = $this->viewRenderer->render('partials/settings/backups/watch-history-preview.php', ['save' => $save, 'preview' => $preview]);

        return Response::html($preview === null ? $html : $html . $this->viewRenderer->render('partials/settings/backups/watch-history-lines.php', [
            'service' => ConnectionTypeCatalog::label($save->service),
            'preview' => $preview,
        ]));
    }

    /** POST /ui/settings/watch-history/{name}/delete deletes a save and answers the table. */
    public function delete(Request $request): Response
    {
        $save = $this->store->find($request->getStringRoute('name'));
        if ($save === null) {
            return Response::html($this->renderTable(''));
        }
        $deleted = $this->store->delete($save)->log($this->resultHandler, __METHOD__);

        return Response::html($this->renderTable($deleted->isFailure() ? ReaderMessage::of($deleted) : ''));
    }

    private function gone(Request $request): Response
    {
        $this->logger->notice('No watch history named ' . $request->getStringRoute('name') . '.', LogCategory::forClass(self::class));

        return ApiResponder::error('That watch history is no longer there.', 404, 'not_found');
    }

    /**
     * Why this save cannot be put back now, or '' when it can: its server is gone or off, or the
     * connection does not let Tabularr change watch history.
     */
    private function restoreRefusal(WatchHistorySave $save): string
    {
        $connection = $this->servers->find($save->connectionKey);
        if ($connection === null || !$connection->enabled) {
            return $this->serverRefusal($save);
        }

        return $connection->allows(ConnectionChange::WatchHistory) ? '' : ConnectionChange::WatchHistory->isOffIn($connection);
    }

    /**
     * Why this save has no server to go to, or '' when its server is there and on. The Restore
     * button in the save's row reads this, and the dialog the button opens reads
     * {@see restoreRefusal()} again when it opens, so a server turned off while the page is open
     * is still refused there. A connection that does not allow the change keeps its button,
     * because the dialog's preview still shows what the save holds.
     */
    private function serverRefusal(WatchHistorySave $save): string
    {
        $connection = $this->servers->find($save->connectionKey);

        return match (true) {
            $connection === null => $save->connectionName . ' is no longer connected, so this history has nowhere to go.',
            !$connection->enabled => WatchHistoryRestoreSystemTask::isOff($connection),
            default => '',
        };
    }

    private function renderTable(string $problem): string
    {
        $saves = $this->store->saves();
        $refusals = [];
        foreach ($saves as $save) {
            $refusals[$save->name] = $this->serverRefusal($save);
        }

        return $this->viewRenderer->render('partials/settings/backups/watch-history-table.php', [
            'saves' => $saves,
            'problem' => $problem,
            'unavailable' => $this->servers->unavailableReason(),
            'restoreRefusals' => $refusals,
        ]);
    }

    /**
     * The titles of a save the app still has, by id.
     *
     * @return array<int, string>
     */
    private function titles(WatchHistorySave $save): array
    {
        $ids = [];
        $read = $this->store->readMarks($save, static function (SavedWatchMark $mark) use (&$ids): void {
            if ($mark->titleId > 0) {
                $ids[$mark->titleId] = true;
            }
        })->log($this->resultHandler, __METHOD__);
        $names = $read->isFailure() ? $read : $this->files->titleNames(array_keys($ids))->log($this->resultHandler, __METHOD__);

        return $names->isSuccess() && is_array($names->getValue()) ? $names->getValue() : [];
    }

    /** @param Result<mixed> $launched */
    private function started(Result $launched): Response
    {
        if ($launched->isFailure()) {
            $this->logger->notice('A watch history task was not started: ' . $launched->getMessage(), LogCategory::forClass(self::class));

            return ApiResponder::error(ReaderMessage::of($launched), 422, 'invalid_argument');
        }
        $payload = $launched->getValue();

        return ApiResponder::ok(['job_id' => is_array($payload) ? Cast::toInt($payload['job_id'] ?? 0) : 0]);
    }
}
