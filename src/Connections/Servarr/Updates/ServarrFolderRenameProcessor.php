<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Config\Cli\RunOptions;
use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\EmptyIdTag;
use App\Library\Rename\RepeatedYear;
use App\Library\Scanner\FolderIdParser;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

class ServarrFolderRenameProcessor
{
    /** The `status` Sonarr 4, Sonarr 5 and Radarr give an item whose provider removed its id. */
    private const string DELETED_STATUS = 'deleted';

    private const string NO_SUGGESTION = 'Could not read the suggested title folder';

    public function __construct(
        private readonly RunOptions          $runOptions,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly ServarrLookupClient $servarrLookupClient,
        private readonly ServarrItemClient   $servarrItemClient,
        private readonly TitlePathResolver   $titlePathResolver,
        private readonly MediaTypeClassifier $mediaTypeClassifier,
    ) {}

    /**
     * @param array<string, mixed> $item
     * @param TaskRunFile[]|null $taskRunFiles
     * @param (\Closure(string): void)|null $beforeRequest Called with the folder's new path right before the request that moves it is sent.
     * @return Result<MediaManagerFolderRename>
     */
    public function renameTitleDirectory(
        ServarrContext $context,
        array          $item,
        ?array         $taskRunFiles = null,
        ?\Closure      $beforeRequest = null,
    ): Result {
        $currentTitlePath = PathNormalizer::normalize($context->getTitlePath());

        $suggested = $this->suggestFolder($context, $item);
        if ($suggested->isFailure()) {
            return Result::dependencyFailure($suggested->getMessage());
        }
        $suggestion = $suggested->getValue();
        if (!$suggestion->supported) {
            return Result::successWithObject(new MediaManagerFolderRename(null, MediaManagerFolderRenameState::Unsupported));
        }
        if ($suggestion->holdsAnotherTitle()) {
            $this->logger->info(sprintf(
                'Refusing to rename the title folder %s: its ID %s-%s names %s, and the media manager holds %s, %s-%s.',
                LogText::path($currentTitlePath),
                $suggestion->idType,
                $suggestion->folderId,
                LogText::name($suggestion->folderIdTitle ?? ''),
                LogText::name($suggestion->heldTitle),
                $suggestion->idType,
                $suggestion->managerId,
            ), LogCategory::forClass(self::class));
            return Result::successWithObject(new MediaManagerFolderRename(null, MediaManagerFolderRenameState::HoldsAnotherTitle, $suggestion));
        }
        if ($suggestion->suggestedFolder === null) {
            return Result::dependencyFailure(self::NO_SUGGESTION);
        }
        $currentFolder = $suggestion->currentFolder;
        $targetFolder = $suggestion->suggestedFolder;
        if (!ServarrRenamePath::isPlainFolderName($targetFolder, self::windowsNames($context))) {
            $this->logger->warning(sprintf(
                'Refusing to rename the title folder %s to "%s", because the suggestion is not one folder name.',
                LogText::path($currentTitlePath),
                LogText::path($targetFolder),
            ), LogCategory::forClass(self::class));
            return Result::dependencyFailure('The suggested title folder is not one folder name: ' . LogText::path($targetFolder));
        }

        if ($currentFolder === $targetFolder) {
            return Result::successWithObject(new MediaManagerFolderRename($targetFolder, MediaManagerFolderRenameState::AlreadyMatches));
        }

        return $this->requestMove($context, $item, $currentTitlePath, $targetFolder, '', $beforeRequest);
    }

    /**
     * Asks the media manager to move the item's folder to `$targetFolder` in the same parent
     * folder, a name Tabularr chose for Shorten Long Paths for Windows, with the media manager
     * moving the files. The answer carries the ID the media manager holds the title under, so the
     * name can be kept on purpose against it.
     *
     * @param array<string, mixed> $item
     * @param (\Closure(string): void)|null $beforeRequest Called with the folder's new path right before the request that moves it is sent.
     * @return Result<MediaManagerFolderRename>
     */
    public function moveTitleDirectory(ServarrContext $context, array $item, string $targetFolder, ?\Closure $beforeRequest = null): Result
    {
        $currentTitlePath = PathNormalizer::normalize($context->getTitlePath());
        if (!ServarrRenamePath::isPlainFolderName($targetFolder, self::windowsNames($context))) {
            return Result::invalidArgumentFailure('The new title folder is not one folder name: ' . LogText::path($targetFolder));
        }
        $externalId = Cast::toString($item[$context->getMeta()->externalIdField] ?? '');
        $managerId = $externalId === '' || $externalId === '0' ? '' : $context->getIdType() . '-' . $externalId;
        if (basename($currentTitlePath) === $targetFolder) {
            return Result::successWithObject(new MediaManagerFolderRename($targetFolder, MediaManagerFolderRenameState::AlreadyMatches, managerId: $managerId));
        }

        return $this->requestMove($context, $item, $currentTitlePath, $targetFolder, $managerId, $beforeRequest);
    }

    /**
     * Sends the item's new path with `moveFiles`, or in a dry run only logs it, and answers the
     * state of the request.
     *
     * @param array<string, mixed> $item
     * @param (\Closure(string): void)|null $beforeRequest
     * @return Result<MediaManagerFolderRename>
     */
    private function requestMove(ServarrContext $context, array $item, string $currentTitlePath, string $targetFolder, string $managerId, ?\Closure $beforeRequest): Result
    {
        $itemId = Cast::toInt($item['id'] ?? 0);
        $newTitlePath = PathNormalizer::normalize(
            rtrim(dirname($currentTitlePath), '/') . '/' . $targetFolder,
        );

        // Sonarr and Radarr move a folder onto one that is already there by moving its files
        // into it and replacing any file of the same name, so a taken name is refused before
        // anything is asked, in a dry run as well. A rename that changes only the letter case
        // of the same folder finds that folder itself on a file system that ignores case.
        if (FileTransfer::isTakenByAnother($currentTitlePath, $newTitlePath)) {
            $this->logger->warning(sprintf(
                'Refusing to rename the title folder %s to "%s", because a folder or file of that name is already there, and the media manager would move the title\'s files into it and replace any file of the same name.',
                LogText::path($currentTitlePath),
                LogText::path($targetFolder),
            ), LogCategory::forClass(self::class));

            return Result::fileSystemFailure(sprintf(
                'A folder or file named "%s" is already there, and moving the title folder onto it would put its files into that folder and replace any file of the same name.',
                LogText::path($targetFolder),
            ));
        }

        if ($this->runOptions->isDryRun()) {
            $this->logger->info('DRY RUN: would rename title folder:');
            $this->logger->info(LogText::path($currentTitlePath));
            $this->logger->info(LogText::path($newTitlePath));
            return Result::successWithObject(new MediaManagerFolderRename($targetFolder, MediaManagerFolderRenameState::Requested, newTitlePath: $newTitlePath, managerId: $managerId));
        }

        $mapper = new PathMapper($context->getPathMappings());
        $remotePath = $mapper->toUniqueRemote($newTitlePath);
        if ($remotePath === null) {
            $this->logger->warning(
                'Refusing to rename the title folder from ' . LogText::path($currentTitlePath) . ' to ' . LogText::path($newTitlePath)
                . '. Remote path candidates: ' . implode(', ', $mapper->toNormalizedRemoteCandidates($newTitlePath)) . '.',
                LogCategory::forClass(self::class),
            );
            return Result::fileSystemFailure("The title folder has no unique remote path\n" . LogText::path($newTitlePath));
        }

        if (PathNormalizer::normalize(Cast::toString($item['path'] ?? $context->getTitlePath())) === PathNormalizer::normalize($remotePath)) {
            return Result::successWithObject(new MediaManagerFolderRename($targetFolder, MediaManagerFolderRenameState::AlreadyRequested, newTitlePath: $newTitlePath, itemId: $itemId, managerId: $managerId));
        }

        if ($beforeRequest !== null) {
            $beforeRequest($newTitlePath);
        }
        $success = $this->putItemPath($context, $itemId, $remotePath, true, $item);

        if (!$success) {
            return Result::commandFailure('The media manager did not accept the title path update');
        }

        $this->logger->info('Renamed title folder:');
        $this->logger->info(LogText::path($currentTitlePath));
        $this->logger->info(LogText::path($newTitlePath));

        return Result::successWithObject(new MediaManagerFolderRename($targetFolder, MediaManagerFolderRenameState::Requested, newTitlePath: $newTitlePath, itemId: $itemId, managerId: $managerId));
    }

    /**
     * Reads the folder name the media manager suggests for the item, and sends nothing.
     *
     * The suggestion is the lookup's `folder`, or the last part of its `path`, by the item's
     * external id, without an ID tag that holds no ID and with a repeated year removed. An item
     * the media manager marks deleted at the provider keeps no readable suggestion on Radarr, so
     * it answers with no folder rather than failing. A lookup that answers an unheld record under another id names the
     * provider's replacement.
     *
     * A folder whose own id differs from the item's is looked up by that id too. An answer
     * under the folder's id is a live title other than the one the media manager holds,
     * unless the provider replaced the item's id with it. An empty answer is a deleted id, and
     * an answer under another id is a replaced one. A lookup that goes unanswered fails, so a
     * rename never goes ahead unchecked.
     *
     * @param array<string, mixed> $item
     * @return Result<MediaManagerFolderSuggestion>
     */
    public function suggestFolder(ServarrContext $context, array $item): Result
    {
        $currentTitlePath = PathNormalizer::normalize($context->getTitlePath());
        $currentFolder = $this->titlePathResolver->getTitleFolderName($currentTitlePath);

        $mediaKind = $this->mediaTypeClassifier->getMediaKind($currentTitlePath);
        if ($mediaKind !== MediaKind::Movie && $mediaKind !== MediaKind::Series) {
            return Result::successWithObject(MediaManagerFolderSuggestion::unsupported($currentFolder));
        }

        $idField = $context->getMeta()->externalIdField;
        $externalId = Cast::toString($item[$idField] ?? '');
        if ($externalId === '' || $externalId === '0') {
            return Result::dependencyFailure('The media manager record has no external identifier');
        }
        $goneAtSource = strtolower(Cast::toString($item['status'] ?? '')) === self::DELETED_STATUS;

        $lookup = $this->servarrLookupClient->getLookupItem($context, $externalId);
        $lookupFolder = $lookup === null ? '' : trim(Cast::toString($lookup['folder'] ?? ''));
        if ($lookup !== null && $lookupFolder === '' && isset($lookup['path'])) {
            $lookupFolder = PathNormalizer::baseName(rtrim(Cast::toString($lookup['path']), '/'));
        }
        if ($lookupFolder === '' && !$goneAtSource) {
            return Result::dependencyFailure(self::NO_SUGGESTION);
        }

        $replacementId = null;
        if ($lookup !== null && !isset($lookup['id'])) {
            $carriedId = Cast::toString($lookup[$idField] ?? '');
            $replacementId = $carriedId !== '' && $carriedId !== '0' && $carriedId !== $externalId ? $carriedId : null;
        }

        $idType = $context->getIdType();
        $folderId = Cast::toString(FolderIdParser::parse($currentFolder)[$idType] ?? '');
        $folderIdTitle = null;
        if ($folderId !== '' && $folderId !== strtolower($externalId) && $folderId !== $replacementId) {
            $answered = $this->servarrLookupClient->findLookupItem($context, $folderId)->log($this->resultHandler, __METHOD__);
            if ($answered->isFailure()) {
                return Result::dependencyFailure("Could not look up the folder's own ID " . $idType . '-' . $folderId);
            }
            if ($answered->isSuccess() && Cast::toString($answered->getValue()[$idField] ?? '') === $folderId) {
                $folderIdTitle = self::titleAndYear($answered->getValue());
            }
        }

        // The folder keeps the media manager's own spelling, accents and symbols included, so
        // it matches the title and the path Sonarr or Radarr holds for it.
        return Result::successWithObject(new MediaManagerFolderSuggestion(
            currentFolder  : $currentFolder,
            suggestedFolder: $lookupFolder === '' ? null : RepeatedYear::keptOnce(EmptyIdTag::leftOut($lookupFolder)),
            supported      : true,
            idType         : $idType,
            managerId      : $externalId,
            goneAtSource   : $goneAtSource,
            replacementId  : $replacementId,
            heldTitle      : self::titleAndYear($item),
            folderId       : $folderId,
            folderIdTitle  : $folderIdTitle,
            managerTitle   : trim(Cast::toString($item['title'] ?? '')),
        ));
    }

    /**
     * Whether a title folder's new name is read as a Windows name, in which a backslash
     * separates folders. The folder lives on the media manager's system and on this host, so a
     * name that Windows on either side would split is not one folder name.
     */
    private static function windowsNames(ServarrContext $context): bool
    {
        return $context->usesWindowsPaths() || HostPlatform::current()->isWindows();
    }

    /**
     * A record's title with its year after it, as `Romance (2002)`. A title that already ends
     * in its year, as Sonarr spells some, keeps the one year.
     *
     * @param array<string, mixed> $record
     */
    private static function titleAndYear(array $record): string
    {
        $title = trim(Cast::toString($record['title'] ?? ''));
        $year = Cast::toInt($record['year'] ?? 0);
        if ($year <= 0 || str_ends_with($title, '(' . $year . ')')) {
            return $title;
        }

        return ltrim($title . ' (' . $year . ')');
    }

    /**
     * PUTs the item's `path` field to $newPath over a fresh read of the item, so a change made
     * in the app since an earlier cached read survives.
     *
     * $moveFiles controls whether Servarr itself moves the files. With `true`, the
     * Rename Title Folders to Match Media Manager flow above, Servarr computes its own target folder name and
     * moves the files there. With `false`, the move or rename task has already moved the
     * files on disk, so this only points Servarr's stored path at the new location without
     * touching disk again. That is the mode
     * {@see \App\Connections\Servarr\Updates\ServarrProcessor::syncTitleFolderPath()} uses.
     */
    public function updateItemPath(ServarrContext $context, int $itemId, string $newPath, bool $moveFiles = false): bool
    {
        $read = $this->servarrItemClient->fetchItem($context, $itemId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return false;
        }
        return $this->putItemPath($context, $itemId, $newPath, $moveFiles, $read->getValue());
    }

    /**
     * Writes the target path over the current record supplied by the action's fresh read.
     * @param array<string, mixed> $item
     */
    private function putItemPath(ServarrContext $context, int $itemId, string $newPath, bool $moveFiles, array $item): bool
    {
        $current = PathNormalizer::normalize(Cast::toString($item['path'] ?? $context->getTitlePath()));
        $new = PathNormalizer::normalize($newPath);
        if ($current === $new) {
            return true;
        }

        $item['path'] = $new;
        $put = $this->servarrItemClient->putItem($context, $itemId, $item, $moveFiles)->log($this->resultHandler, __METHOD__);
        if ($put->isFailure()) {
            return false;
        }
        if (!$put->getValue()->isAccepted()) {
            $this->logger->error(
                'Failed ' . $context->getType() . ' path update: ' . $put->getValue()->refusal,
                LogCategory::forClass(self::class),
            );
            return false;
        }

        return true;
    }

}
