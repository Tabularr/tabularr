<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\Owed\RenamedFileReads;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * What follows a change of the owed reads of a series whose files were renamed.
 *
 * While a media server is awaited to list renamed files, the card of the series says Updating for
 * that server and {@see EpisodeGuard} marks nothing on it. So each settled read judges the series
 * again, because the merge of that read ran while the reads were still owed, and tells every open
 * page to draw the series' card again, because its cell now says a count, All correct, or a later
 * time.
 */
class RenamedSeriesEnds
{
    /** The series one live update names, which keeps the event of a renamed library small. */
    private const int TITLES_PER_EVENT = 500;

    public function __construct(
        private readonly RenamedFileReads $reads,
        private readonly EpisodeGuard $guard,
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The series of those among these files that were renamed, read before the rows of the files are
     * settled, because a file that left the ledger is not found there again.
     *
     * @param list<int> $mediaFileIds
     * @return list<int>
     */
    public function seriesOf(array $mediaFileIds): array
    {
        $titles = $mediaFileIds === [] ? null : $this->reads->titlesOf($mediaFileIds)->log($this->resultHandler, __METHOD__);

        return $titles !== null && $titles->isSuccess() ? $titles->getValue() : [];
    }

    /**
     * Takes off the marks a merge set between the rename and the moment its reads were recorded.
     *
     * @param list<int> $mediaFileIds The files reads were recorded for.
     */
    public function recorded(array $mediaFileIds): void
    {
        $titleIds = $this->seriesOf($mediaFileIds);
        if ($titleIds !== []) {
            $this->guard->check($titleIds)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Judges these series again and has every open page draw their cards again.
     *
     * @param list<int> $titleIds {@see seriesOf()} of the rows that were settled.
     */
    public function settled(array $titleIds): void
    {
        if ($titleIds === []) {
            return;
        }
        $this->guard->check($titleIds)->log($this->resultHandler, __METHOD__);
        foreach (array_chunk($titleIds, self::TITLES_PER_EVENT) as $chunk) {
            $this->publisher->publishEvent(MercureTopics::tasks(), new ProviderMatchesChangedEvent($chunk, redraw: true, serverReads: true))
                ->log($this->resultHandler, __METHOD__);
        }
    }
}
