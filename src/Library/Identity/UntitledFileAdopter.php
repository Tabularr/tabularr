<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Paths\TitlePathResolver;

/**
 * Joins the files without a title in a title's folder to the title, when the title is created
 * there or moves there, and the side files that waited beside a film kept loose to the film's
 * title, as {@see LooseSideFileTitles} pairs them.
 *
 * A picture walked before its album's first track has no title, as {@see TitleMakingFileRule}
 * decides, and the fast path never resolves it again. The title's creation is the one moment
 * that changes its answer, so the resolver's callers run this inside the write that created it.
 * Each file takes the item a scan would give it, and a file joined here is no longer a candidate.
 */
class UntitledFileAdopter
{
    public function __construct(
        private readonly MediaFileRepository          $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaItemIdentityResolver    $mediaItemIdentityResolver,
        private readonly TitlePathResolver            $titlePathResolver,
        private readonly LooseSideFileTitles          $looseSideFileTitles,
        private readonly LoggerInterface              $logger,
    ) {}

    /**
     * Joins the waiting files under `$titlePath` to title `$titleId`. It runs inside the caller's
     * write transaction.
     *
     * @return Result<list<int>> The ids of the files that joined.
     */
    public function adopt(int $titleId, string $titlePath, string $now): Result
    {
        if ($titleId < 1 || $titlePath === '') {
            return Result::successWithArray([]);
        }

        $candidates = $this->mediaFileRepository->findLiveUntitledFilesUnder($titlePath);
        if ($candidates->isFailure()) {
            return Result::databaseFailure($candidates->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        // A film kept loose takes the side files beside it that waited for it, whose paths start
        // with its own name.
        $sideFilePrefix = $this->looseSideFileTitles->sideFilePrefix($titlePath);
        $sideFiles = $sideFilePrefix === null ? Result::successWithArray([]) : $this->mediaFileRepository->findLiveUntitledFilesStartingWith($sideFilePrefix);
        if ($sideFiles->isFailure()) {
            return Result::databaseFailure($sideFiles->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $joined = [];
        foreach ([...$candidates->getValue(), ...$sideFiles->getValue()] as $candidate) {
            $filePath = $candidate['file_path'];
            // A file below a folder that is a title of its own under a title folder exception
            // belongs to that title, so only a file whose title path is this one joins.
            $ownTitlePath = $this->looseSideFileTitles->titlePathOf($filePath, $this->titlePathResolver->getTitlePath($filePath));
            if (!PathNormalizer::equalsOnDisk($ownTitlePath, $titlePath)) {
                continue;
            }

            [$mediaKind, $volumeNumber, $entryNumbers] = $this->mediaItemIdentityResolver->parseFileEntries($filePath);
            $mediaItemId = $this->mediaItemIdentityResolver->resolveItemIdForEntries(
                $titleId,
                $mediaKind,
                $volumeNumber,
                $entryNumbers,
                $now,
                FileExtension::of($filePath),
                [],
                $filePath,
                $titlePath,
            );
            if ($mediaItemId < 1) {
                $this->logger->warning('No item resolved for the file without a title ' . LogText::path($filePath) . ', so it stays without one.', LogCategory::forClass(self::class));
                continue;
            }

            $relinked = $this->mediaFileLifecycleRepository->relinkMediaFileItem($candidate['id'], $mediaItemId);
            if ($relinked->isFailure()) {
                return Result::databaseFailure($relinked->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $joined[] = $candidate['id'];
        }

        if ($joined !== []) {
            $this->logger->verbose(sprintf('%s without a title joined the title at %s.', CountFormatter::withNoun(count($joined), 'file', 'files'), LogText::path($titlePath)), LogCategory::forClass(self::class));
        }

        return Result::successWithArray($joined, 'Files without a title adopted.', LogLevel::Debug);
    }
}
