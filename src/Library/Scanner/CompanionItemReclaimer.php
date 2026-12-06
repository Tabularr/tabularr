<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;

/**
 * Moves a companion file onto the episode, the track or the film extra it names, once the media
 * that names the same one has been walked.
 *
 * A companion may find an entry item and never create one, which is what stops a
 * `Show - S01E11 - Name.mkv.part` minting an episode the show does not have. The cost is an
 * order dependency: a companion resolved before its media finds nothing, joins the title's own
 * item, and stays there, because {@see FileChangeClassifier}'s fast path re-resolves nothing
 * that has not changed.
 *
 * A walk processes a slice's media before its companions, so a first scan places every
 * companion at its first resolve and this moves nothing. The order still arises across scans:
 * a subtitle whose own watch scan runs before its video's, or one in a later slice than its
 * video on a scan of an indexed library.
 *
 * This runs once at the end of the file pass, over
 * {@see ScanState::getChangedTitlePaths()} and nothing wider. That is the scope
 * docs/LIBRARY_SCAN_CONTRACT.md requires: a scan that changed no title issues no statement,
 * a scan that inserted a video has that video's title in the ledger, and a first full scan has
 * every title. It asks the resolver's find-only lookup, which reads the part as the scan does,
 * so there is one identity rule, a part 2 subtitle finds part 2, and this never creates an item.
 *
 * It is self-extinguishing in the contract's sense: moving a file off the title item removes
 * it from the candidate read, so the same rows never come back on the next run.
 *
 * A row of the New Subtitles page follows its subtitle file to the item the file is moved to,
 * through the trigger of {@see \App\Core\Database\Schema\CurrentSchema::newSubtitlesFollowFileTrigger()}.
 */
final class CompanionItemReclaimer
{
    public function __construct(
        private readonly MediaFileRepository       $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaIdentityRepository   $mediaIdentityRepository,
        private readonly MediaItemIdentityResolver $mediaItemIdentityResolver,
        private readonly LoggerInterface           $logger,
    ) {}

    /**
     * `$progress` counts the changed titles checked, which is every one with a row.
     *
     * @param list<string> $changedTitlePaths The scan's changed-title ledger.
     * @return Result<int> Number of files moved onto an entry item.
     */
    public function reclaim(array $changedTitlePaths, WorkProgressListener $progress = new NullWorkProgress()): Result
    {
        if ($changedTitlePaths === []) {
            return Result::successWithInt(0, 'No title changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $identities = $this->mediaIdentityRepository->findTitleIdentitiesByPaths($changedTitlePaths);
        if ($identities->isFailure()) {
            return Result::databaseFailure($identities->getMessage());
        }

        // A path with no title row is absent from the map rather than present with a zero id,
        // which is what a ledger entry for a title the reconcile rolled back looks like.
        /** @var array<int, string> $titlePaths */
        $titlePaths = [];
        foreach ($identities->getValue() as $titlePath => $identity) {
            if ($identity['id'] > 0) {
                $titlePaths[$identity['id']] = (string) $titlePath;
            }
        }
        if ($titlePaths === []) {
            return Result::successWithInt(0, 'No changed title has a row.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $titles = count($titlePaths);
        $progress->advance(0, $titles);
        $candidates = $this->mediaFileRepository->findLiveCompanionsOnEntrylessItems(
            array_keys($titlePaths),
            FileTypeService::primaryMediaExtensions(),
        );
        if ($candidates->isFailure()) {
            return Result::databaseFailure($candidates->getMessage());
        }

        // The lookup checked every title, and the ones with a companion to move count as each
        // is reclaimed.
        $checked = $titles - count($candidates->getValue());
        $progress->advance($checked, $titles);
        $moved = 0;
        foreach ($candidates->getValue() as $titleId => $titleCandidates) {
            $progress->advance(++$checked, $titles);
            $titleMoved = $this->reclaimTitle($titleId, $titlePaths[$titleId] ?? '', $titleCandidates);
            if ($titleMoved->isFailure()) {
                // One title's write failing is not a reason to abandon the rest, and the scan
                // itself is unaffected either way, because the rows are already indexed and
                // only their item link is wrong.
                $this->logger->warning('Title ' . $titleId . ': ' . $titleMoved->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            $moved += $titleMoved->getValue();
        }

        $moved > 0
            ? $this->logger->info('Moved ' . $moved . ' companion file(s) onto the entry or the extra they name.', LogCategory::forClass(self::class))
            : $this->logger->debug('No companion file was waiting for its media.', LogCategory::forClass(self::class));

        return Result::successWithInt($moved, 'Reclaim complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<array{id: int, file_path: string, media_item_id: int}> $candidates
     * @return Result<int>
     */
    private function reclaimTitle(int $titleId, string $titlePath, array $candidates): Result
    {
        $moved = 0;
        foreach ($candidates as $candidate) {
            $foundItemId = $this->mediaItemIdentityResolver->findItemForCompanion($titleId, $candidate['file_path'], $titlePath);
            if ($foundItemId === null || $foundItemId === $candidate['media_item_id']) {
                continue;
            }

            $relink = $this->mediaFileLifecycleRepository->relinkMediaFileItem($candidate['id'], $foundItemId);
            if ($relink->isFailure()) {
                return $relink;
            }
            $this->logger->verbose(sprintf(
                'Moved %s onto media_item %d, which its media created.',
                LogText::name(basename($candidate['file_path'])),
                $foundItemId,
            ), LogCategory::forClass(self::class));
            $moved++;
        }

        return Result::successWithInt($moved);
    }
}
