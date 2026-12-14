<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaTitleMovePair;
use App\Library\Identity\MediaTitleMovePairRepository;
use App\Tasks\System\KeepAsOneTitleLauncher;
use App\Web\Presenters\MovedTitleRow;

/**
 * Metadata Matches' Moved view: the pairs of titles a copy then a delete left, and the two
 * decisions a person makes on one.
 *
 * Keep as One Title launches the task {@see KeepAsOneTitleLauncher} names, which waits for a
 * running scan, folds the pair and queues a Scan & Update of the folder, so its media manager,
 * media server and provider rows are read at the new place.
 * Keep Both records the decision and offers the pair no more. See docs/MEDIA_IDENTITY.md
 * "A title copied then deleted is offered as a pair".
 */
class MovedTitleReview implements SharedCountSource
{
    public function __construct(
        private readonly MediaTitleMovePairRepository $pairs,
        private readonly KeepAsOneTitleLauncher $foldLauncher,
        private readonly TitleArtworkUrls $artworkUrls,
        private readonly ResultHandler $resultHandler,
        private readonly SharedCounts $kept,
    ) {}

    /**
     * How many pairs wait, among titles of these kinds or of every kind, 0 when the count
     * cannot be read. A search counts only the pairs the search finds by name, year, folder, or ID.
     *
     * It is read each time from the index of the open pairs, so the Moved view's count
     * always matches the rows it lists. A failed read counts 0.
     *
     * @param list<MediaKind>|null $kinds
     */
    public function count(?array $kinds = null, ?TitleSearch $search = null): int
    {
        $count = $this->pairs->countOpen(self::titleKinds($kinds), $search)->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /**
     * How many pairs of every kind wait, for the top bar and the Metadata Matches overview, which
     * read it on every page, so it is stored once for every worker and counted again by the
     * process that changed a table it reads, see {@see SharedCounts}. 0 when it cannot be read.
     *
     * The count reads the stored `open` state of each pair, which a scan and each decision keep
     * current. Any other write to the files of a pair's titles, such as a removed library path, a
     * file restored from the trash, or a task that deletes files, leaves it behind, so the open
     * pairs are also read from the files whenever those tables changed, and the stored state is
     * set to what they say. That read costs a few seeks for every pair ever recorded, so it is
     * stored like a count, and writes to the pairs themselves leave it current, because each
     * writer of a pair sets its state. The state read from the files is written only while no
     * table that read touched has changed since, so a Keep Both or a pair a scan recorded during
     * the read is never written over, and the next page reads the open pairs again instead.
     */
    public function waiting(): int
    {
        $this->kept->remember(
            'moved-title-open-pairs',
            fn(): Result => $this->pairs->openPairIds(),
            ['main.media_title_move_pairs'],
            fn(array $open): bool => $this->pairs->markOpen(array_values(array_filter($open, is_int(...))))->log($this->resultHandler, __METHOD__)->isSuccess(),
        )->log($this->resultHandler, __METHOD__);
        $count = $this->kept->remember('moved-title-pairs', fn(): Result => $this->pairs->countOpen())->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /** Counts again the count {@see waiting()} reads, when a write left it stale. */
    public function refreshSharedCounts(): void
    {
        $this->waiting();
    }

    /**
     * One page of the pairs that wait, the earliest found first. A search keeps the pairs it
     * finds by name, year, folder, or ID.
     *
     * @param list<MediaKind>|null $kinds
     * @return Result<list<MovedTitleRow>>
     */
    public function page(?array $kinds, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $read = $this->pairs->openPage(self::titleKinds($kinds), $limit, $offset, $search);
        if ($read->isFailure()) {
            return $read;
        }

        $posters = $this->artworkUrls->posters(array_map(static fn(MediaTitleMovePair $pair): int => $pair->titleId, $read->getValue()));

        return Result::successWithArray(
            array_map(static fn(MediaTitleMovePair $pair): MovedTitleRow => new MovedTitleRow($pair, $posters[$pair->titleId] ?? ''), $read->getValue()),
            'Moved title pairs read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Launches Keep as One Title for an open pair. The task waits for a running scan, because
     * the scan holds the id of the title the fold removes.
     *
     * @return Result<string> The notice the page shows.
     */
    public function keepOne(int $pairId): Result
    {
        $found = $this->pairs->findOpen($pairId);
        if ($found->isFailure()) {
            return $found;
        }
        $pair = $found->getValue();
        if (!$pair instanceof MediaTitleMovePair) {
            return Result::invalidArgumentFailure('This pair is no longer offered. Reload the page.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->foldLauncher->launch($pair->pairId, $pair->newTitlePath, 'manual');
    }

    /**
     * Keeps both titles of the pair and offers it no more.
     *
     * @return Result<string> The notice the page shows.
     */
    public function keepBoth(int $pairId): Result
    {
        $kept = $this->pairs->keepApart($pairId, DbClock::now());
        if ($kept->isFailure()) {
            return $kept;
        }
        if ($kept->getValue() === 0) {
            return Result::invalidArgumentFailure('This pair is no longer offered. Reload the page.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString('Both titles are kept, and this pair is not offered again.', 'Moved title pair kept apart.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<MediaKind>|null $kinds
     * @return list<string>|null
     */
    private static function titleKinds(?array $kinds): ?array
    {
        return $kinds === null ? null : array_map(static fn(MediaKind $kind): string => $kind->titleKind(), $kinds);
    }
}
