<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Cli\RunEnvironment;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\ValueObjects\TitleMetadata;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerTitleListing;
use App\MediaManager\MediaManagerTitleListings;

/**
 * Moves a title whose folder is gone to the new folder its media manager now lists its item at,
 * before a scan resolves the new folder's files. See docs/MEDIA_IDENTITY.md "A title folder
 * moved outside the app keeps its title".
 *
 * A candidate is a title of the same kind that holds a media manager row and carries the new
 * folder's TheTVDB or TMDB id, or, for a folder with no id, the same folder name, an album's
 * with its artist folder where its library keeps one. Its folder must be gone from a parent that
 * answers, the nearest folder above it that is still there up to its library folder, and the
 * connection serving the new folder must list the candidate's item there by the id its row
 * stores. A new folder moves a title only when exactly one candidate passes and that candidate
 * passes for no other folder. Only a candidate whose folder is gone costs a request.
 */
class MovedTitleClaims
{
    /** The candidates checked for one folder, the first by id. */
    private const int CANDIDATES_PER_FOLDER = 3;

    public function __construct(
        private readonly MediaIdentityRepository   $repository,
        private readonly TitleMetadataParser       $metadataParser,
        private readonly MediaManagerPathRouter    $router,
        private readonly MediaManagerTitleListings $listings,
        private readonly MediaWriteTransaction     $writeTransaction,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
        private readonly TitleFolderName           $folderName,
        private readonly ShortenedFileNameRepository $shortenedNames,
        private readonly MediaLocationMoveRepository $storedPaths,
    ) {}

    /**
     * Moves the titles these folders claim, and returns the moved ids by their new folder. A
     * folder a title already holds claims nothing, except a folder that only a title merged into
     * the claimed one still has, because the two are the same title and trade their folders.
     *
     * @param array<string, string> $folderFiles a file in each title folder, by the folder's path
     * @return array<string, int>
     */
    public function claim(array $folderFiles, string $now): array
    {
        $moved = [];
        foreach ($this->claimedBy($folderFiles) as $folder => $title) {
            if ($this->move($title['id'], $title['path'], $folder, $now)) {
                $moved[$folder] = $title['id'];
            }
        }

        return $moved;
    }

    /**
     * Has a title and every stored path in its old folder follow to `$folder`, by the rules of
     * {@see claim()}, and says whether one did.
     *
     * A task calls it through {@see \App\Library\Services\LiveFileRegistrar} before it adds a file
     * of a folder no scan has read, such as the folder of a rename that was stopped after Sonarr or
     * Radarr had moved it. The task would otherwise make a second title there, without the tags and
     * the history of the first. A scan only moves the title, because it finds each file again by its
     * content. Nothing follows to a folder that already holds a file or another title of the library,
     * because a path can have only one live row.
     */
    public function follow(string $folder, string $filePath, string $now): bool
    {
        $title = $this->claimedBy([$folder => $filePath])[$folder] ?? null;
        $location = $title === null ? null : MediaLocationMove::fromInput($title['path'], $folder)->log($this->resultHandler, __METHOD__);
        if ($title === null || $location === null || $location->isFailure()) {
            return false;
        }
        // What stands at the folder is read in the write, so a rename that moved the same title a
        // moment before is seen, and a second move does not take what the first moved there.
        $rewritten = $this->writeTransaction->run(function () use ($location, $folder): Result {
            $standing = $this->storedPaths->conflictsUnder($folder, $location->getValue()->oldPrefix);
            if ($standing->isFailure() || array_sum($standing->getValue()) > 0) {
                return $standing->isFailure() ? $standing : Result::noOp('The folder holds a file or a title of the library already.');
            }
            $moved = $this->storedPaths->rewrite($location->getValue());

            return $moved->isFailure() ? $moved : $this->storedPaths->settleLibrariesUnder($folder);
        });
        if ($rewritten instanceof Result && $rewritten->getStatus() === ResultStatus::NoOp) {
            return false;
        }

        return $this->movedOrLogged($rewritten, $title['id'], $title['path'], $folder);
    }

    /**
     * The one title each folder claims, with the folder it had.
     *
     * @param array<string, string> $folderFiles
     * @return array<string, array{id: int, path: string}>
     */
    private function claimedBy(array $folderFiles): array
    {
        $known = $this->repository->findTitleIdentitiesByPaths(array_map(strval(...), array_keys($folderFiles)));
        $this->resultHandler->log($known, __METHOD__);
        if (!$known->isSuccess()) {
            return [];
        }
        $merged = $this->storedPaths->keptTitlesOfMergedAt(array_map(strval(...), array_keys($known->getValue())))->log($this->resultHandler, __METHOD__);
        $keptAt = $merged->isSuccess() ? $merged->getValue() : [];
        $newFolders = [];
        foreach (array_diff_key($folderFiles, array_diff_key($known->getValue(), $keptAt)) as $folder => $filePath) {
            $newFolders[(string) $folder] = $this->metadataParser->parse((string) $folder, $filePath);
        }

        $listingByFolder = $this->listingsOf($newFolders);
        if ($listingByFolder === []) {
            return [];
        }

        /** @var array<int, list<string>> $foldersByTitle */
        $foldersByTitle = [];
        /** @var array<string, list<int>> $titlesByFolder */
        $titlesByFolder = [];
        /** @var array<int, string> $oldPaths */
        $oldPaths = [];
        foreach ($this->candidatesOf(array_intersect_key($newFolders, $listingByFolder)) as $folder => $candidates) {
            $checked = 0;
            foreach ($candidates as $titleId => $oldPath) {
                if ($checked >= self::CANDIDATES_PER_FOLDER || !TitleFolderPresence::isGoneFromAnsweringParent($oldPath, $this->folderName->levels($oldPath))) {
                    continue;
                }
                $checked++;
                $listed = $listingByFolder[$folder]->listsTitleAt($oldPath, $folder)->log($this->resultHandler, __METHOD__);
                if ($listed->isSuccess() && $listed->getValue() === true) {
                    $foldersByTitle[$titleId][] = $folder;
                    $titlesByFolder[$folder][] = $titleId;
                    $oldPaths[$titleId] = $oldPath;
                }
            }
        }

        $claimed = [];
        foreach ($titlesByFolder as $folder => $titleIds) {
            $titleId = $titleIds[0];
            if (count($titleIds) !== 1) {
                $this->logger->warning(sprintf(
                    'No title moved to "%s", because its media manager lists %d titles whose folders are gone there.',
                    LogText::path($folder),
                    count($titleIds),
                ), LogCategory::forClass(self::class));
                continue;
            }
            if (count($foldersByTitle[$titleId]) !== 1) {
                $this->logger->warning(sprintf(
                    'Title %d did not move to "%s", because its media manager lists it at %d new folders.',
                    $titleId,
                    LogText::path($folder),
                    count($foldersByTitle[$titleId]),
                ), LogCategory::forClass(self::class));
                continue;
            }
            if (isset($keptAt[$folder]) && $keptAt[$folder] !== $titleId) {
                $this->logger->verbose(sprintf(
                    'Title %d did not move to "%s", because that is the folder of a title merged into title %d.',
                    $titleId,
                    LogText::path($folder),
                    $keptAt[$folder],
                ), LogCategory::forClass(self::class));
                continue;
            }
            $claimed[$folder] = ['id' => $titleId, 'path' => $oldPaths[$titleId]];
        }

        return $claimed;
    }

    /**
     * The listing of the media manager serving each folder, for the folders one serves.
     *
     * @param array<string, TitleMetadata> $newFolders
     * @return array<string, MediaManagerTitleListing>
     */
    private function listingsOf(array $newFolders): array
    {
        $listings = [];
        foreach ($newFolders as $folder => $metadata) {
            if ($metadata->getKind() === null) {
                continue;
            }
            $listing = $this->router->serviceFor($this->listings, $folder);
            if ($listing !== null) {
                $listings[$folder] = $listing;
            }
        }

        return $listings;
    }

    /**
     * Each folder's candidates, title id to stored path, in id order. A folder with an id finds
     * them by the id, and the rest share one read by folder name.
     *
     * @param array<string, TitleMetadata> $newFolders
     * @return array<string, array<int, string>>
     */
    private function candidatesOf(array $newFolders): array
    {
        $candidates = [];
        /** @var array<string, list<string>> $namedByKind */
        $namedByKind = [];
        foreach ($newFolders as $folder => $metadata) {
            $kind = (string) $metadata->getKind();
            if ($metadata->getTvdbId() === null && $metadata->getTmdbId() === null) {
                $namedByKind[$kind][] = $folder;
                continue;
            }
            $found = $this->repository->findHeldTitlesWithId($folder, $kind, $metadata->getTvdbId(), $metadata->getTmdbId(), self::CANDIDATES_PER_FOLDER + 1);
            $this->resultHandler->log($found, __METHOD__);
            if ($found->isSuccess() && $found->getValue() !== []) {
                $candidates[$folder] = $found->getValue();
            }
        }

        foreach ($namedByKind as $kind => $folders) {
            $found = $this->repository->findHeldTitlesInFoldersNamed(array_map(basename(...), $folders), $kind);
            $this->resultHandler->log($found, __METHOD__);
            if (!$found->isSuccess()) {
                continue;
            }
            foreach ($folders as $folder) {
                $key = $this->folderName->key($folder, $kind);
                $matching = array_filter($found->getValue(), fn(string $path): bool => $path !== $folder && $this->folderName->key($path, $kind) === $key);
                if ($matching !== []) {
                    $candidates[$folder] = $matching;
                }
            }
        }

        return $candidates;
    }

    private function move(int $titleId, string $oldPath, string $folder, string $now): bool
    {
        // The files keep the names they had, so a name Shorten Long Paths for Windows gave one
        // stays marked as its own at the new folder, in the same write as the title. The Title
        // History row names the scan's run and that the title's media manager lists it there,
        // because the scan found the folder moved and did not move it.
        $cause = TitleChangeCause::found(RunEnvironment::jobId(), true);
        $moved = $this->writeTransaction->run(function () use ($titleId, $oldPath, $folder, $now, $cause): Result {
            $title = $this->storedPaths->withMergedTitlesAside(
                $oldPath,
                $folder,
                fn(): Result => $this->repository->moveTitleToPath($titleId, $folder, $now, $cause),
                $cause,
            );

            return $title->isFailure() ? $title : $this->shortenedNames->moveFolder($oldPath, $folder);
        });

        return $this->movedOrLogged($moved, $titleId, $oldPath, $folder);
    }

    /** Whether the write that moved the title committed, logged either way. */
    private function movedOrLogged(mixed $moved, int $titleId, string $oldPath, string $folder): bool
    {
        if (!$moved instanceof Result || $moved->isFailure()) {
            $this->logger->error(sprintf(
                'Title %d was not moved to "%s": %s',
                $titleId,
                LogText::path($folder),
                $moved instanceof Result ? $moved->getMessage() : 'the write did not commit.',
            ), LogCategory::forClass(self::class));
            return false;
        }

        $this->logger->info(sprintf(
            'Title %d moved with its folder, where its media manager lists it: "%s" to "%s".',
            $titleId,
            LogText::path($oldPath),
            LogText::path($folder),
        ), LogCategory::forClass(self::class));

        return true;
    }
}
