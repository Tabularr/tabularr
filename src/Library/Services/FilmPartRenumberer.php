<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\Model\MediaKind;
use App\Config\Model\MediaKindGrain;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\MediaPartParser;

/**
 * Renumbers the parts of the films a movie library indexed before parts followed Plex's stack.
 *
 * A film whose own title holds `Part 2` sat on a part-2 item with no part 1 beside it. This
 * renumbers each such item in place to the part {@see FilmPartStacks} reads from its folder,
 * so the item keeps its id and its history. Where the title already has an item for that part,
 * every row moves onto it together and the emptied item stays. Re-read Names runs it, and V154
 * leaves that refresh owed to every movie library. Running it again finds nothing to renumber.
 */
class FilmPartRenumberer
{
    public function __construct(
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly MediaIdentityRepository  $mediaIdentityRepository,
        private readonly MediaTypeClassifier      $mediaTypeClassifier,
        private readonly MediaPartParser          $mediaPartParser,
        private readonly FilmPartStacks           $filmPartStacks,
        private readonly MediaWriteTransaction    $mediaWriteTransaction,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
    ) {}

    /**
     * `failed` counts the titles a read or a write failed for, which renumber nothing and are
     * left for the next run.
     *
     * @param array<array-key, string> $paths Configured library paths, or one of them.
     * @return Result<array{items: int, failed: int}>
     */
    public function renumberUnder(array $paths): Result
    {
        $rowsResult = $this->mediaFileScopeRepository->findFilesOnTitleAndExtraItemsUnderPaths($paths)
            ->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure()) {
            return Result::databaseFailure($rowsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // Only a title with a live video whose name holds a part index can change, so the
        // rest of the library is never read again.
        $titlePaths = [];
        foreach ($rowsResult->getValue() as $row) {
            if ($row['live'] && FileTypeService::isPrimaryMediaExtension($row['file_extension'])
                && $this->mediaPartParser->mayStack(basename($row['file_path']), MediaKind::Movie)
                && $this->mediaTypeClassifier->getMediaKind($row['file_path'])?->grain() === MediaKindGrain::Title) {
                $titlePaths[$row['media_title_id']] = $row['title_path'];
            }
        }

        $now = DbClock::now();
        $items = 0;
        $failed = 0;
        foreach ($titlePaths as $titleId => $titlePath) {
            $renumbered = $this->renumberTitle($titleId, $titlePath, $now);
            if ($renumbered->isFailure()) {
                // One title failing is not a reason to leave the rest, and a second run picks
                // this one up, because nothing of it was renumbered.
                $this->logger->warning('Title ' . $titleId . ': ' . $renumbered->getMessage(), LogCategory::forClass(self::class));
                $failed++;
                continue;
            }
            $items += $renumbered->getValue();
        }

        return Result::successWithArray(['items' => $items, 'failed' => $failed], self::sentence($items), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** What a run did, as one sentence, or an empty string when nothing was renumbered. */
    public static function sentence(int $items): string
    {
        if ($items === 0) {
            return '';
        }

        return 'Renumbered the parts of ' . CountFormatter::withNoun($items, 'film item', 'film items') . '.';
    }

    /** @return Result<int> */
    private function renumberTitle(int $titleId, string $titlePath, string $now): Result
    {
        $renumbered = $this->mediaWriteTransaction->run(function () use ($titleId, $titlePath, $now): Result {
            $files = $this->mediaIdentityRepository->findLiveTitleFiles($titleId);
            if ($files->isFailure()) {
                return $files;
            }

            return $this->filmPartStacks->renumberTitle($titleId, $files->getValue(), $titlePath, null, $now);
        });
        if (!$renumbered instanceof Result) {
            return Result::databaseFailure('The part renumbering of title ' . $titleId . ' did not commit.');
        }
        if ($renumbered->isFailure()) {
            return Result::databaseFailure($renumbered->getMessage());
        }

        return Result::successWithInt($renumbered->getValue());
    }
}
