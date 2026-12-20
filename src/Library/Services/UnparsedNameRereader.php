<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Identity\MediaItemIdentityResolver;

/**
 * Reads the names of the files under a library path again, and links the ones that now parse.
 *
 * A name is read when the file is indexed, so turning on a library path's episode notations
 * leaves every file already scanned reading as it did. The only answer before this was Purge
 * Scanned Data, which deletes the identity chain and every file's history to change one
 * setting. This keeps both: it moves a file's `media_item_id` to the item its episodes resolve
 * to, and the volume, the entries and the item that episode needs are found or created exactly
 * as a scan would. What it never touches is `media_files`. No file row is inserted, none is
 * soft-deleted, no path changes, and `media_file_events` is untouched.
 *
 * The scope is the parse state `Unparsed`, which is a media file the scan gave an item of its
 * own because it could read no entry from the name. A file that already parsed is not re-read,
 * because the chain is the answer and a second reading of a name that worked can only disagree
 * with it.
 *
 * Nothing is deleted. Moving a file off its dedicated item leaves that item holding no file,
 * and only the user-confirmed purge removes identity. See docs/MEDIA_IDENTITY.md. Such an item
 * is reachable by nothing, costs one row, and Purge Scanned Data reaps it.
 *
 * The parse runs before the resolve, so a name that still reads as nothing mints no row at all.
 * `MediaItemIdentityResolver::resolveItemIdForEntries()` answers an unresolvable entry with a
 * fresh dedicated item, which here would be churn: a new empty identity for every file the
 * setting did not reach.
 */
class UnparsedNameRereader
{
    public function __construct(
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaFileScopeRepository  $mediaFileScopeRepository,
        private readonly MediaItemIdentityResolver $mediaItemIdentityResolver,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
    ) {}

    /**
     * @param array<array-key, string> $paths Configured library paths, or one of them.
     * @return Result<array{examined: int, linked: int, unchanged: int}>
     */
    public function rereadUnder(array $paths): Result
    {
        $candidatesResult = $this->mediaFileScopeRepository->findUnparsedFilesUnderPaths($paths)
            ->log($this->resultHandler, __METHOD__);
        if ($candidatesResult->isFailure()) {
            return Result::databaseFailure($candidatesResult->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $candidates = $candidatesResult->getValue();
        $now = DbClock::now();
        $linked = 0;

        foreach ($candidates as $candidate) {
            if ($this->relink($candidate, $now)) {
                $linked++;
            }
        }

        $examined = count($candidates);
        $counts = [
            'examined'  => $examined,
            'linked'    => $linked,
            'unchanged' => $examined - $linked,
        ];

        return Result::successWithArray($counts, $this->sentence($counts), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array{id: int, file_path: string, file_extension: string, media_item_id: int, media_title_id: int} $candidate
     * @return bool True when the file is on the episodes its name gives now.
     */
    private function relink(array $candidate, string $now): bool
    {
        $filePath = $candidate['file_path'];
        if ($filePath === '' || $candidate['media_title_id'] < 1) {
            return false;
        }

        [$mediaKind, $volumeNumber, $entryNumbers] = $this->mediaItemIdentityResolver
            ->parseFileEntries($filePath);
        if ($volumeNumber === null || $entryNumbers === []) {
            return false;
        }

        $itemId = $this->mediaItemIdentityResolver->resolveItemIdForEntries(
            $candidate['media_title_id'],
            $mediaKind,
            $volumeNumber,
            $entryNumbers,
            $now,
            $candidate['file_extension'],
            [],
            // The path, so two parts of one episode stay two identities by their folder's stack.
            $filePath,
            ownFileId: $candidate['id'],
        );
        if ($itemId < 1) {
            return false;
        }
        if ($itemId === $candidate['media_item_id']) {
            // The file's own line went along, so the file is linked where that line holds the episodes now.
            $linked = $this->mediaItemIdentityResolver->isOnEpisodes($itemId, $volumeNumber, $entryNumbers)->log($this->resultHandler, __METHOD__);

            return $linked->isSuccess() && $linked->getValue();
        }

        $relinkResult = $this->mediaFileLifecycleRepository->relinkMediaFileItem($candidate['id'], $itemId)
            ->log($this->resultHandler, __METHOD__);
        if ($relinkResult->isFailure()) {
            $this->logger->warning(
                'Could not link ' . LogText::path($filePath) . ': ' . $relinkResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return false;
        }

        return true;
    }

    /**
     * @param array{examined: int, linked: int, unchanged: int} $counts
     */
    private function sentence(array $counts): string
    {
        if ($counts['examined'] === 0) {
            return 'Every file under this path had already been read.';
        }

        if ($counts['linked'] === 0) {
            return sprintf(
                'Read %s again, and none of them names an episode this path can read.',
                CountFormatter::withNoun($counts['examined'], 'unparsed name', 'unparsed names'),
            );
        }

        return sprintf(
            'Read %s again and linked %s to an episode.',
            CountFormatter::withNoun($counts['examined'], 'unparsed name', 'unparsed names'),
            CountFormatter::format($counts['linked']),
        );
    }
}
