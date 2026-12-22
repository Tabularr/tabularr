<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MusicTagIdentityRefiner;

/**
 * Gives a side file the video, the episode, the track, or the film extra it names, once the media
 * that names the same one has been walked.
 *
 * A side file may find an episode or a video and may never create one, which is what stops a
 * `Show - S01E11 - Name.mkv.part` minting an episode the show does not have. The cost is an
 * order dependency: a side file resolved before its video names no video, and stays so, because
 * {@see FileChangeClassifier}'s fast path re-resolves nothing that has not changed.
 *
 * A walk processes a slice's media before its side files, so a first scan places every side file
 * at its first resolve and this changes nothing. The order still arises across scans: a subtitle
 * whose own watch scan runs before its video's, or one in a later slice than its video on a scan of
 * an indexed library.
 *
 * This runs once at the end of the file pass, over
 * {@see ScanState::getChangedTitlePaths()} and nothing wider. That is the scope
 * docs/LIBRARY_SCAN_CONTRACT.md requires: a scan that changed no title issues no statement,
 * a scan that inserted a video has that video's title in the ledger, and a first full scan has
 * every title. It asks the resolver's find-only placement, which reads the part as the scan does,
 * so there is one identity rule, a part 2 subtitle finds part 2, and this never creates an episode.
 *
 * It is self-extinguishing in the contract's sense: a side file's line that names a video leaves
 * the candidate read, and one whose name still belongs to no video is written only where what it
 * holds changed, so the same rows change nothing on the next run.
 *
 * A row of the New Subtitles page follows its subtitle file to the line of the video it names,
 * through the triggers of {@see \App\Core\Database\Schema\CurrentSchema::sideFileLineTriggers()}.
 */
final class CompanionItemReclaimer
{
    public function __construct(
        private readonly MediaFileRepository       $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaIdentityRepository   $mediaIdentityRepository,
        private readonly MediaItemIdentityResolver $mediaItemIdentityResolver,
        private readonly LoggerInterface           $logger,
        private readonly MusicTagIdentityRefiner   $musicTagIdentityRefiner,
    ) {}

    /**
     * `$progress` counts the changed titles checked, which is every one with a row.
     *
     * @param list<string> $changedTitlePaths The scan's changed-title ledger.
     * @return Result<int> Number of side files given a video or what their names hold.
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
        $candidates = $this->mediaFileRepository->findLiveSideFilesWithoutVideo(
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

        // A cue sheet names the tracks of the whole-album file beside it, so the changed albums that
        // hold one are decided again, and a sheet added beside a file an earlier scan read is read.
        $cued = $this->musicTagIdentityRefiner->refineCueSheetTitles(array_keys($titlePaths));
        if ($cued->isFailure()) {
            $this->logger->warning('Could not read the cue sheets of the changed albums: ' . $cued->getMessage(), LogCategory::forClass(self::class));
        }

        $moved > 0
            ? $this->logger->info(self::reclaimedLine($moved), LogCategory::forClass(self::class))
            : $this->logger->debug('No side file was waiting for its video.', LogCategory::forClass(self::class));

        return Result::successWithInt($moved, 'Reclaim complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<array{id: int, file_path: string, media_item_id: int}> $candidates
     * @return Result<int>
     */
    private function reclaimTitle(int $titleId, string $titlePath, array $candidates): Result
    {
        $moved = 0;
        $now = DbClock::now();
        foreach ($candidates as $candidate) {
            $placed = $this->mediaItemIdentityResolver->placeSideFile($titleId, $candidate['id'], $candidate['media_item_id'], $candidate['file_path'], $titlePath, $now);
            if ($placed->isFailure()) {
                return $placed;
            }
            $lineId = $placed->getValue();
            if ($lineId === null) {
                continue;
            }
            if ($lineId !== $candidate['media_item_id']) {
                $relink = $this->mediaFileLifecycleRepository->relinkMediaFileItem($candidate['id'], $lineId);
                if ($relink->isFailure()) {
                    return $relink;
                }
            }
            $this->logger->verbose(sprintf(
                'Gave %s line %d what its name holds.',
                LogText::name(basename($candidate['file_path'])),
                $lineId,
            ), LogCategory::forClass(self::class));
            $moved++;
        }

        return Result::successWithInt($moved);
    }

    /** The line of the side files given back to the video, the episode, or the extra they name. */
    private static function reclaimedLine(int $sideFiles): string
    {
        return 'Gave ' . CountFormatter::withNoun($sideFiles, 'side file', 'side files') . ' the video, the episode, or the extra ' . CountFormatter::noun($sideFiles, 'it names', 'they name') . '.';
    }
}
