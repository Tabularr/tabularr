<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Config\Model\PathMapper;
use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\ConnectionNotAsked;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Models\ServarrQualityProfile;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\SonarrSeriesFields;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrCustomFormatProcessor;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

class ServarrProcessor
{
    public function __construct(
        private readonly LoggerInterface              $logger,
        private readonly ServarrContextProcessor      $servarrContextProcessor,
        private readonly ServarrTitleResolver         $titleResolver,
        private readonly ServarrCommandProcessor      $servarrCommandProcessor,
        private readonly ServarrTagProcessor          $servarrTagProcessor,
        private readonly ServarrFolderRenameProcessor $servarrFolderRenameProcessor,
        private readonly ServarrCustomFormatProcessor $servarrCustomFormatProcessor,
        private readonly ServarrFilesClient           $servarrFilesClient,
        private readonly ServarrFileEditorProcessor   $servarrFileEditorProcessor,
        private readonly MediaManagerSatelliteRepository       $mediaManagerSatelliteRepository,
        private readonly LidarrUpdateProcessor        $lidarrUpdateProcessor,
        private readonly ResultHandler                $resultHandler,
        private readonly ServarrTitleHolder           $servarrTitleHolder,
        private readonly ServarrOwedPathSender        $owedPaths,
        private readonly ServarrLanguageClient        $servarrLanguageClient,
        /**
         * The open run over files, which asks a connection that did not answer, or that the
         * connection monitor holds unavailable, nothing more. Optional for the tests that build
         * the processor without one, and the container names it.
         */
        private readonly ?ConnectionRunWatch          $runWatch = null,
        private readonly ?TitlesKeptFromTheirFolder   $keptTitles = null,
    ) {}

    /**
     * Points a Servarr title's stored path at its new location after an on-disk folder move
     * or rename, without asking Servarr to move the files again, because the move or rename
     * task has moved them. It then optionally rescans, so Servarr re-verifies the files are
     * present at the new path.
     *
     * A plain {@see rescan()} cannot recover this case on its own, because Servarr looks
     * inside the folder it knows about, so after an external move it sees every file missing
     * rather than relocated. This method fixes the pointer.
     *
     * The local media_titles path is updated first and never depends on the external checkbox
     * or on API availability. A title that cannot take its new folder here, because another title
     * holds that folder, is logged as an error, and the media manager is told of the folder all the
     * same, because its files are there. The next library scan merges the two titles. With external updates enabled, the same product-neutral PUT
     * serves Sonarr and Radarr. A title the service holds at another folder moves only here.
     * A path write the service does not take is owed, and {@see ServarrOwedPathSender} sends it
     * when the service answers, so the title is not refused as a copy of the folder it left.
     * Returns true when the local title was relocated and every requested external action
     * succeeded.
     */
    public function syncTitleFolderPath(
        string $oldTitlePath,
        string $newTitlePath,
        bool $updateServarr = true,
        bool $rescan = true,
    ): bool {
        $pathContext = $this->servarrContextProcessor->create($oldTitlePath)
            ?? $this->servarrContextProcessor->create($newTitlePath);
        if ($pathContext?->isLidarr()) {
            return $this->lidarrUpdateProcessor->syncFolderPath(
                $pathContext,
                $oldTitlePath,
                $newTitlePath,
                $updateServarr && $pathContext->notifiesOnChanges(),
            );
        }

        $connectionId = $pathContext?->getDbId();
        $titleResult = $this->mediaManagerSatelliteRepository->findTitleByPath($oldTitlePath, $connectionId);
        $this->resultHandler->log($titleResult, __METHOD__);
        if ($titleResult->isFailure()) {
            return false;
        }

        $title = $titleResult->getValue();
        $localPathAlreadyUpdated = false;
        if ($title === null) {
            $currentTitleResult = $this->mediaManagerSatelliteRepository->findTitleByPath($newTitlePath, $connectionId);
            $this->resultHandler->log($currentTitleResult, __METHOD__);
            if ($currentTitleResult->isFailure()) {
                return false;
            }
            $title = $currentTitleResult->getValue();
            $localPathAlreadyUpdated = $title !== null;
        }

        if ($title === null) {
            $this->logger->debug(
                'syncTitleFolderPath: no local title found at path: ' . LogText::path($oldTitlePath),
                LogCategory::forClass(self::class),
            );
            return false;
        }

        $isMovedHere = true;
        if (!$localPathAlreadyUpdated) {
            $localUpdate = $this->mediaManagerSatelliteRepository->updateTitlePathById($title['id'], $newTitlePath, DbClock::now());
            $isMovedHere = $localUpdate->isSuccess();
            if ($localUpdate->isFailure()) {
                $this->keptTitles?->note($oldTitlePath, $newTitlePath, $localUpdate->getMessage());
            }
        }

        if (!$updateServarr || ($pathContext !== null && !$pathContext->notifiesOnChanges())) {
            $this->logger->info('Updated local title path after folder move.', LogCategory::forClass(self::class));
            return $isMovedHere;
        }

        if ($connectionId === null || $connectionId < 1) {
            $this->logger->warning(
                'Refusing to update an external title path without a connection-scoped satellite identity: '
                . LogText::path($oldTitlePath) . ' → ' . LogText::path($newTitlePath),
                LogCategory::forClass(self::class),
            );
            return false;
        }

        if ($title['connection_id'] !== $connectionId) {
            $this->logger->warning(
                'The title path update was refused because this connection has no matching satellite identity.',
                LogCategory::forClass(self::class),
            );
            return false;
        }

        if ($title['servarr_title_id'] < 1) {
            $this->logger->debug(
                'syncTitleFolderPath: title was never synced to Servarr at path: ' . LogText::path($oldTitlePath),
                LogCategory::forClass(self::class),
            );
            return false;
        }

        $context = $this->resolveContext($newTitlePath, __FUNCTION__);
        if ($context === null) {
            return false;
        }
        if ($context->getDbId() !== $connectionId || $title['connection_id'] !== $context->getDbId()) {
            $this->logger->warning(
                'Refusing to send Servarr title ID ' . $title['servarr_title_id']
                . ' to a different connection after a cross-library move: '
                . LogText::path($oldTitlePath) . ' → ' . LogText::path($newTitlePath),
                LogCategory::forClass(self::class),
            );
            return false;
        }

        $mapper = new PathMapper($context->getPathMappings());
        $remotePath = $mapper->toUniqueRemote($newTitlePath);
        if ($remotePath === null) {
            $this->logger->warning(
                'Refusing to update the title path from ' . LogText::path($oldTitlePath) . ' to ' . LogText::path($newTitlePath)
                . '. Remote path candidates: ' . implode(', ', $mapper->toNormalizedRemoteCandidates($newTitlePath)) . '.',
                LogCategory::forClass(self::class),
            );
            return false;
        }

        // A connection the run cannot ask is owed the path, which it is sent once it answers.
        if (!$this->mayAsk($context, $oldTitlePath)) {
            $this->owedPaths->owe($context, $title['id'], $title['servarr_title_id'], $oldTitlePath, $newTitlePath, $this->notAskedSentence($context));
            return false;
        }

        // A copy of the item in another root folder keeps its id, and pointing the item at the
        // copy's new folder would leave the folder the service holds behind.
        $held = $this->servarrTitleHolder->readHeldItem($context, $title['servarr_title_id'], [$oldTitlePath, $newTitlePath]);
        if ($held->isFailureOrNoOp()) {
            if ($held->getStatus() === ResultStatus::Failure) {
                $this->owedPaths->owe($context, $title['id'], $title['servarr_title_id'], $oldTitlePath, $newTitlePath, $held->getMessage());
                return false;
            }
            $this->logger->info(
                $held->getMessage() . ' Only the path here moved, to ' . LogText::path($newTitlePath) . '.',
                LogCategory::forClass(self::class),
            );
            return true;
        }

        $updated = $this->servarrFolderRenameProcessor->updateItemPath($context, $title['servarr_title_id'], $remotePath, moveFiles: false);
        if (!$updated) {
            $this->owedPaths->owe($context, $title['id'], $title['servarr_title_id'], $oldTitlePath, $newTitlePath, 'It did not accept the path update.');
            return false;
        }

        $this->logger->info('Synced Servarr title path: ' . LogText::path($oldTitlePath) . ' → ' . LogText::path($newTitlePath), LogCategory::forClass(self::class));

        if (!$rescan) {
            return true;
        }

        // The title at the new folder here is another one, so the item is named by its own id.
        return $isMovedHere ? $this->rescan($newTitlePath) : $this->servarrCommandProcessor->sendRescanCommand($context, $title['servarr_title_id'], $context->getRescanCommand());
    }

    /** Opens a run, whose rescans of a whole Lidarr root folder wait for {@see endRun()}. */
    public function beginRun(): void
    {
        $this->lidarrUpdateProcessor->beginRun();
    }

    /** Sends each rescan of a whole Lidarr root folder the run held, once. */
    public function endRun(): void
    {
        $this->lidarrUpdateProcessor->endRun();
    }

    /** Whether a run is open. */
    public function runIsOpen(): bool
    {
        return $this->lidarrUpdateProcessor->runIsOpen();
    }

    /**
     * Sends a rescan command when the connection covers the path and enables change notifications.
     * Returns false when a required identity is missing or the requested command fails.
     *
     * With `$reads`, a Sonarr or Radarr rescan of a path a title holds is waited for, and the title
     * is added to `$reads` once it ends, so the caller reads it again: the rescan gives a renamed
     * file a new ID and reads its quality from the new name. A path no title holds is rescanned
     * without a wait, because there is no title to read. A Lidarr rescan is waited for only with
     * `$waitsForLidarr`, and its album is not read again here.
     */
    public function rescan(string $titlePath, ?ServarrRescanReads $reads = null, bool $waitsForLidarr = false): bool
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return true;
        }
        if (!$context->notifiesOnChanges()) {
            $this->logger->debug(
                NameMark::fromStars('Skipping *arr rescan; connection has *Scan Requests* set to *Off*.'),
                LogCategory::forClass(self::class),
            );
            return true;
        }
        if (!$this->mayAsk($context, $titlePath)) {
            return false;
        }

        if ($context->isLidarr()) {
            return $waitsForLidarr ? $this->lidarrUpdateProcessor->rescanAndWait($context, $titlePath) : $this->lidarrUpdateProcessor->rescanPath($context, $titlePath);
        }

        $itemId = $this->resolvedItemId($context, $titlePath, __METHOD__);
        if ($itemId === null) {
            return false;
        }

        $readPath = $reads === null ? null : $this->titlePathOf($titlePath);
        if ($reads !== null && $readPath !== null) {
            $waited = $this->servarrCommandProcessor->rescanAndWait($context, $itemId)->log($this->resultHandler, __METHOD__);
            if (!$waited->isSuccess()) {
                // A connection the rescan found down names the title in the run's closing line.
                $this->mayAsk($context, $titlePath);

                return false;
            }
            $reads->add($context->getType(), $readPath);

            return true;
        }

        $commandName = $context->getRescanCommand();
        if (!$this->servarrCommandProcessor->sendRescanCommand($context, $itemId, $commandName)) {
            $this->mayAsk($context, $titlePath);

            return false;
        }

        $dash = '----------------------------';
        $this->logger->debug($dash);
        $this->logger->info(
            'Rescan command sent successfully for '
            . LogText::name($context->getEntityLabel())
            . ' ID ' . $itemId . ' (path: ' . LogText::path($titlePath) . ')',
        );
        $this->logger->debug($dash);
        return true;
    }

    /**
     * The Sonarr series or Radarr movie a title folder belongs to.
     *
     * A folder no Sonarr or Radarr connection covers, and a Lidarr folder, are a no-op,
     * because the caller has nothing to ask. A title the connection has not matched is a
     * failure logged as a warning.
     *
     * @return Result<ServarrTitleRef>
     */
    public function resolveTitle(string $titlePath): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::noOp('No Sonarr or Radarr connection covers "' . LogText::path($titlePath) . '".');
        }
        if ($context->isLidarr()) {
            return Result::noOp('Tabularr renames files through Sonarr and Radarr, not Lidarr, so "' . LogText::path($titlePath) . '" is left alone.');
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if (self::isCopy($found)) {
            return Result::noOp($found->getMessage(), LogLevel::Debug);
        }
        if ($found->isInvalidArgumentFailure()) {
            return Result::invalidArgumentFailure($found->getMessage(), LogLevel::Warning);
        }
        if (!$found->isSuccess()) {
            return $found->getFailureReason() === MediaManagerNoItemReason::NotMatched
                ? Result::commandFailure($found->getMessage(), LogLevel::Warning)->withFailureReason(MediaManagerNoItemReason::NotMatched)
                : Result::commandFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }

        return Result::successWithObject(new ServarrTitleRef($context, Cast::toInt($found->getValue()['id'])));
    }

    /** @return Result<bool> */
    public function addTag(string $titlePath, string $tag): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::successWithBool(false, 'No media manager covers this title');
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if ($found->isInvalidArgumentFailure()) {
            return Result::successWithBool(false, $found->getMessage());
        }
        if (self::isCopy($found)) {
            return Result::successWithBool(false, $found->getMessage(), LogLevel::Debug);
        }
        if (!$found->isSuccess()) {
            return Result::commandFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }
        $item = $found->getValue();
        $itemId = Cast::toInt($item['id']);

        $this->logger->debug(sprintf('addTag("%s") → %s ID %d', $tag, $context->getEndpoint(), $itemId), LogCategory::forClass(self::class));
        return $this->servarrTagProcessor->addTag($context, $itemId, $tag);
    }

    /** @return Result<bool> */
    public function removeTag(string $titlePath, string $tag): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::successWithBool(false, 'No media manager covers this title');
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if ($found->isInvalidArgumentFailure()) {
            return Result::successWithBool(false, $found->getMessage());
        }
        if (self::isCopy($found)) {
            return Result::successWithBool(false, $found->getMessage(), LogLevel::Debug);
        }
        if (!$found->isSuccess()) {
            return Result::commandFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }
        $item = $found->getValue();
        $itemId = Cast::toInt($item['id']);

        $this->logger->debug(sprintf('removeTag("%s") → %s ID %d', $tag, $context->getEndpoint(), $itemId), LogCategory::forClass(self::class));
        return $this->servarrTagProcessor->removeTag($context, $itemId, $tag);
    }

    /**
     * The title's tags, none for a path no connection covers or a title the connection does not
     * hold or Tabularr has no id for, or null when the connection did not answer the lookup of the
     * title or the read of its tags.
     *
     * @return array<array{id: int, label: string, tag: array<string, mixed>}>|null
     */
    public function getTags(string $titlePath): ?array
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return [];
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if ($found->isNoOp() || $found->isInvalidArgumentFailure()) {
            return [];
        }
        if (!$found->isSuccess()) {
            return null;
        }

        return $this->servarrTagProcessor->getTags($context, Cast::toInt($found->getValue()['id']));
    }

    /**
     * The file paths the Servarr API holds for a title path. Sonarr answers relative paths such
     * as "Season 01/Show - S01E01.mkv", and Radarr and Lidarr answer absolute ones.
     *
     * An unheld title is a no-op. A missing identity or unanswered request is a failure.
     *
     * @return Result<list<string>>
     */
    public function getKnownFilePathsByTitlePath(string $titlePath): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::successWithArray([], 'No media manager covers "' . LogText::path($titlePath) . '".', LogLevel::Debug);
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if ($found->isFailureOrNoOp()) {
            return $found;
        }

        return Result::successWithArray(array_values($this->servarrFilesClient->getPaths($context, Cast::toInt($found->getValue()['id']))));
    }

    /**
     * The language names by id of the connection that holds the path, or null when none holds
     * it or it did not answer. A language edit sends only these ids, because each version
     * numbers its own; see {@see ServarrLanguageMapper}.
     *
     * @return array<int, string>|null
     */
    public function languageIds(string $titlePath): ?array
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null || !$this->mayAsk($context, $titlePath)) {
            return null;
        }

        $read = $this->servarrLanguageClient->listLanguageNames($context)->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() ? $read->getValue() : null;
    }

    /**
     * The files the service tracks for the title, or null when it could not be asked. A copy of
     * a title the service holds at another folder has none of its files tracked, so it is empty.
     *
     * @return array<int, ServarrApiFile>|null
     */
    public function getFilesByTitlePath(string $titlePath): ?array
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return null;
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if (self::isCopy($found)) {
            return [];
        }
        if (!$found->isSuccess()) {
            return null;
        }

        return $this->servarrFilesClient->getFiles($context, Cast::toInt($found->getValue()['id']));
    }

    /**
     * @param array<int, array{id: int, fields: array<string, mixed>}> $changes
     * @return array<int, array{fileIds: array<int>, fields: array<string, mixed>, success: bool}>|null
     */
    public function editFiles(string $titlePath, array $changes): ?array
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return null;
        }

        $itemId = $this->resolvedItemId($context, $titlePath, __METHOD__);
        if ($itemId === null) {
            return null;
        }

        if ($changes === []) {
            return [];
        }

        $fileIds = array_fill_keys(array_map(
            static fn(ServarrApiFile $file): int => $file->id,
            $this->servarrFilesClient->getFiles($context, $itemId),
        ), true);
        foreach ($changes as $change) {
            if (!isset($fileIds[$change['id']])) {
                $this->logger->warning('The file update was refused because the connection does not list that file for this title.', LogCategory::forClass(self::class));
                return null;
            }
        }

        $results = $this->servarrFileEditorProcessor->updateFiles($context, $changes);
        foreach ($results as $result) {
            if ($result['success']) {
                $this->servarrFilesClient->invalidate($context, $itemId);
                break;
            }
        }

        return $results;
    }


    /**
     * @param TaskRunFile[]|null $taskRunFiles
     * @param (\Closure(string): void)|null $beforeRequest Called with the folder's new path right before the request that moves it is sent.
     * @return Result<MediaManagerFolderRename>
     */
    public function renameTitleDirectory(string $titlePath, ?array $taskRunFiles = null, ?\Closure $beforeRequest = null): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::dependencyFailure('No media manager owns this title');
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if (self::isCopy($found)) {
            return Result::noOp($found->getMessage(), LogLevel::Debug);
        }
        if (!$found->isSuccess()) {
            return Result::dependencyFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }
        $item = $found->getValue();

        return $this->servarrFolderRenameProcessor->renameTitleDirectory($context, $item, $taskRunFiles, $beforeRequest);
    }

    /**
     * Asks Sonarr or Radarr to move the title's folder to `$folderName`, a name Tabularr chose,
     * with the media manager moving the files. A copy the service holds at another folder is a
     * no-op, as for {@see renameTitleDirectory()}.
     *
     * @param (\Closure(string): void)|null $beforeRequest Called with the folder's new path right before the request that moves it is sent.
     * @return Result<MediaManagerFolderRename>
     */
    public function moveTitleDirectory(string $titlePath, string $folderName, ?\Closure $beforeRequest = null): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::dependencyFailure('No media manager owns this title');
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__);
        if (self::isCopy($found)) {
            return Result::noOp($found->getMessage(), LogLevel::Debug);
        }
        if (!$found->isSuccess()) {
            return Result::dependencyFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }

        return $this->servarrFolderRenameProcessor->moveTitleDirectory($context, $found->getValue(), $folderName, $beforeRequest);
    }

    /**
     * Waits for the move Sonarr or Radarr made of the item's folder to its new path.
     *
     * @return Result<mixed>
     */
    public function awaitTitleFolderMove(string $newTitlePath, int $itemId): Result
    {
        $context = $this->resolveContext($newTitlePath, __FUNCTION__);
        if ($context === null) {
            return Result::dependencyFailure('No media manager owns this title');
        }
        if (!$this->mayAsk($context, $newTitlePath)) {
            return Result::dependencyFailure($this->notAskedSentence($context), LogLevel::Debug)->withFailureReason(ConnectionNotAsked::NotAsked);
        }

        return $this->servarrCommandProcessor->awaitMove($context, $itemId);
    }

    /**
     * The folder the media manager suggests for a title, read without sending it anything.
     *
     * A copy the service holds at another folder is a no-op with
     * {@see MediaManagerNoItemReason::HeldAtAnotherFolder}. A title the service does not hold
     * is a no-op or an invalid argument, and a request that went unanswered is a failure.
     *
     * @return Result<MediaManagerFolderSuggestion>
     */
    public function suggestTitleDirectory(string $titlePath): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::noOp('No media manager covers this title', LogLevel::Debug);
        }

        $found = $this->resolveIn($context, $titlePath, __METHOD__, sendOwedFolder: false);
        if (self::isCopy($found)) {
            return Result::noOp($found->getMessage(), LogLevel::Debug)->withFailureReason(MediaManagerNoItemReason::HeldAtAnotherFolder);
        }
        if ($found->isNoOp() || $found->isInvalidArgumentFailure()) {
            return Result::noOp($found->getMessage(), LogLevel::Debug);
        }
        if (!$found->isSuccess()) {
            return Result::dependencyFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }

        return $this->servarrFolderRenameProcessor->suggestFolder($context, $found->getValue());
    }

    /**
     * The type Sonarr gives the series at a title folder. A series Sonarr does not hold there is a
     * no-op, and so is one no Sonarr covers.
     *
     * @return Result<SonarrSeriesType>
     */
    public function seriesType(string $titlePath): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::noOp('No media manager covers this title', LogLevel::Debug);
        }
        $found = $this->resolveIn($context, $titlePath, __METHOD__, sendOwedFolder: false);
        if ($found->isNoOp() || $found->isInvalidArgumentFailure()) {
            return Result::noOp($found->getMessage(), LogLevel::Debug);
        }
        if (!$found->isSuccess()) {
            return Result::dependencyFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }
        $type = SonarrSeriesFields::seriesType($found->getValue());

        return $type === null
            ? Result::dependencyFailure(LogText::name($context->label()) . ' answered no series type.', LogLevel::Warning)
            : Result::successWithObject($type, 'Read the type of the series.', LogLevel::Debug);
    }

    /**
     * Whether Sonarr keeps the episodes of the series at a title folder in season folders, its Use
     * Season Folders. A series Sonarr does not hold there is a no-op, and so is one no Sonarr covers.
     *
     * @return Result<bool>
     */
    public function seasonFolders(string $titlePath): Result
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return Result::noOp('No media manager covers this title', LogLevel::Debug);
        }
        $found = $this->resolveIn($context, $titlePath, __METHOD__, sendOwedFolder: false);
        if ($found->isNoOp() || $found->isInvalidArgumentFailure()) {
            return Result::noOp($found->getMessage(), LogLevel::Debug);
        }
        if (!$found->isSuccess()) {
            return Result::dependencyFailure($found->getMessage(), $this->failureLevel($context, $titlePath));
        }
        $uses = SonarrSeriesFields::seasonFolders($found->getValue());

        return $uses === null
            ? Result::dependencyFailure(LogText::name($context->label()) . ' did not say whether the series uses season folders.', LogLevel::Warning)
            : Result::successWithBool($uses, $uses ? 'The series uses season folders.' : 'The series does not use season folders.', LogLevel::Debug);
    }

    /**
     * @return array<string, array{totalScore: int, breakdown: array<int, array{id: int, name: string, score: int}>}>|null
     */
    public function getEpisodeFilesCustomFormatScores(string $titlePath): ?array
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return null;
        }

        $itemId = $this->resolvedItemId($context, $titlePath, __METHOD__);
        if ($itemId === null) {
            return null;
        }

        return $this->servarrCustomFormatProcessor->getItemFilesCustomFormatScores($context, $itemId);
    }

    public function getQualityProfile(string $titlePath): ?ServarrQualityProfile
    {
        $context = $this->resolveContext($titlePath, __FUNCTION__);
        if ($context === null) {
            return null;
        }

        $itemId = $this->resolvedItemId($context, $titlePath, __METHOD__);
        if ($itemId === null) {
            return null;
        }

        return $this->servarrCustomFormatProcessor->getItemQualityProfile($context, $itemId);
    }

    /**
     * Whether the resolver refused a copy of a title the service holds at another folder. The
     * resolver logged that at info, and the copy is skipped rather than reported as a failure.
     *
     * @param Result<mixed> $found
     */
    private static function isCopy(Result $found): bool
    {
        return $found->isNoOp() && $found->getFailureReason() === MediaManagerNoItemReason::HeldAtAnotherFolder;
    }

    /** The item id the resolver finds for a path inside the title, or null after it logs why not. */
    private function resolvedItemId(ServarrContext $context, string $titlePath, string $origin): ?int
    {
        $found = $this->resolveIn($context, $titlePath, $origin);

        return $found->isSuccess() ? Cast::toInt($found->getValue()['id']) : null;
    }

    /**
     * The folder one rescan of the path covers: the folder of the title at or holding the path,
     * or '' when no title of a media manager is known there, so the caller rescans the path
     * itself. Sonarr and Radarr rescan a whole series or movie for each request, so one request
     * for each title answers every changed file of it.
     */
    public function rescanScope(string $path): string
    {
        return $this->titlePathOf($path) ?? '';
    }

    /** The folder of the title at or holding `$path`, or null when no title is known there. */
    private function titlePathOf(string $path): ?string
    {
        $found = $this->mediaManagerSatelliteRepository->findTitlePathOf($path)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && is_string($found->getValue()) ? $found->getValue() : null;
    }

    /**
     * The title the context's connection holds at or above the path, as the resolver finds it, or,
     * in a run that may not ask the connection, a failure whose message is the run's sentence for
     * it, such as "Lab Sonarr did not answer.", logged at debug, because the closing line names
     * the connection and why once.
     *
     * @return Result<array<string, mixed>>
     */
    private function resolveIn(ServarrContext $context, string $titlePath, string $origin, bool $sendOwedFolder = true): Result
    {
        if (!$this->mayAsk($context, $titlePath)) {
            /** @var Result<array<string, mixed>> */
            return Result::commandFailure($this->notAskedSentence($context), LogLevel::Debug)->withFailureReason(ConnectionNotAsked::NotAsked);
        }

        return $this->titleResolver->resolve($context, $titlePath, sendOwedFolder: $sendOwedFolder)->log($this->resultHandler, $origin);
    }

    /**
     * The level of a title's failure: a warning, or debug once the open run asks the connection
     * nothing more, because its closing line then names the connection and why.
     */
    private function failureLevel(ServarrContext $context, string $titlePath): LogLevel
    {
        return $this->mayAsk($context, $titlePath) ? LogLevel::Warning : LogLevel::Debug;
    }

    /**
     * Whether the open run, if any, may ask the context's connection about the title at
     * `$titlePath`. A failed request changes the answer, so it is read again after each request,
     * and a title the run does not ask about is named by its folder in the run's closing line.
     *
     * @phpstan-impure
     */
    private function mayAsk(ServarrContext $context, string $titlePath): bool
    {
        return $this->runWatch?->mayAsk($context->getConnectionKey(), basename(PathNormalizer::toUnix($titlePath))) ?? true;
    }

    /** The open run's sentence for a connection it does not ask, such as "Lab Sonarr did not answer." */
    private function notAskedSentence(ServarrContext $context): string
    {
        $sentence = $this->runWatch?->briefly($context->getConnectionKey()) ?? '';

        return $sentence !== '' ? $sentence : $context->label() . ' could not be asked.';
    }

    private function resolveContext(string $titlePath, string $operation): ?ServarrContext
    {
        $context = $this->servarrContextProcessor->create($titlePath);
        if ($context !== null) {
            return $context;
        }

        $this->logger->debug(sprintf(
            'Skipping %s for unsupported media path: %s',
            $operation,
            LogText::path($titlePath),
        ), LogCategory::forClass(self::class));

        return null;
    }
}
