<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\NewSubtitlesChangedEvent;
use App\Realtime\Mercure\Events\NewSubtitlesReadEvent;
use App\Realtime\Mercure\Events\SubtitleArrivedEvent;
use App\Realtime\Mercure\Events\SubtitleDownloadsReadEvent;
use App\Realtime\Mercure\Events\SubtitleRequestFailedEvent;
use App\Realtime\Mercure\Events\SubtitleRequestsEndedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Tells every open page that the New Subtitles page changed, with the number that waits, and
 * raises the toast of a subtitle Bazarr downloaded.
 *
 * It publishes on the tasks topic, which every page subscribes to, so the top bar link and the
 * page follow a task, an upload, or a mark made in another tab. A caller calls it once after
 * the changes of one request or one task's batch, and a scan never calls it, because the link
 * and the page also follow the end of a scan.
 *
 * The toast of a Bazarr download carries its whole sentence and both of its addresses, so a
 * page raises it without a read. Each toast carries an id of its own, so a page that hears the
 * same event again as its subscriber reconnects raises no second toast, while the same subtitle
 * downloaded again later raises a new one.
 */
class NewSubtitlesNotifier
{
    public function __construct(
        private readonly SubtitleChecks $checks,
        private readonly MercurePublisher $publisher,
        private readonly LanguageUtils $languages,
        private readonly NewSubtitleLinks $links,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Publishes the number that waits, with the rows a person marked as checked and those they
     * ignored, which a page that shows them draws as checked or ignored at once.
     *
     * @param list<int> $checkedIds
     * @param list<int> $ignoredIds
     */
    public function changed(array $checkedIds = [], array $ignoredIds = []): void
    {
        $count = $this->checks->waitingCount()->log($this->resultHandler, __METHOD__);
        if ($count->isFailure()) {
            return;
        }

        $this->publisher->publishEvent(MercureTopics::tasks(), new NewSubtitlesChangedEvent($count->getValue(), $checkedIds, $ignoredIds))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Tells every open New Subtitles page that the background stored what a subtitle manager's
     * history says of the subtitles of these rows, or that no subtitle manager answered when it
     * asked about the rows a page asked for, so the page draws those it shows again, with their
     * source or with when Tabularr asks again. The number that waits does not change, so the top
     * bar link is left alone.
     *
     * @param list<int> $newSubtitleIds
     */
    public function downloadsRead(array $newSubtitleIds): void
    {
        if ($newSubtitleIds === []) {
            return;
        }
        $this->publisher->publishEvent(MercureTopics::tasks(), new SubtitleDownloadsReadEvent($newSubtitleIds))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Tells every open New Subtitles page that Read New Subtitles read the subtitles of these rows
     * and kept their alerts, so the page draws those it shows again with their alerts. With
     * `$checked`, the rows are those of videos whose check against the speech ended, and the page
     * draws every one of them again. The number that waits does not change, so the top bar link is
     * left alone.
     *
     * @param list<int> $newSubtitleIds
     */
    public function subtitlesRead(array $newSubtitleIds, bool $checked = false): void
    {
        if ($newSubtitleIds === []) {
            return;
        }
        $this->publisher->publishEvent(MercureTopics::tasks(), new NewSubtitlesReadEvent($newSubtitleIds, $checked))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Raises the toast of the subtitle Bazarr downloaded that row `$newSubtitleId` holds, on
     * every open page. A row that is gone, or that cannot be read, raises none.
     */
    public function bazarrDownloaded(int $newSubtitleId): void
    {
        $listings = $this->checks->listingsByIds([$newSubtitleId])->log($this->resultHandler, __METHOD__);
        $listing = $listings->isSuccess() ? ($listings->getValue()[0] ?? null) : null;
        if ($listing === null) {
            return;
        }
        $language = ListWords::joined(array_map($this->languages->displayName(...), $listing->languages()));
        $event = new SubtitleArrivedEvent(
            bin2hex(random_bytes(8)),
            BazarrArrivalSentence::of($listing, $language),
            $this->links->review($listing->id),
            $this->links->page(),
        );

        $this->publisher->publishEvent(MercureTopics::tasks(), $event)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Raises the toast of a request to the subtitle manager that did not end as asked, with why,
     * on every open page. The row of the subtitle keeps one short alert, and the sentence is the
     * toast's.
     */
    public function requestFailed(string $sentence): void
    {
        $this->publisher->publishEvent(MercureTopics::tasks(), new SubtitleRequestFailedEvent(bin2hex(random_bytes(8)), $sentence))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Tells every open page that the run that sent these requests ended, with the sentence that
     * says what happened, so the line New Subtitles showed when they were asked says it.
     *
     * @param list<int> $requests
     */
    public function requestsEnded(array $requests, string $sentence, bool $done): void
    {
        $this->publisher->publishEvent(MercureTopics::tasks(), new SubtitleRequestsEndedEvent(bin2hex(random_bytes(8)), $requests, $sentence, $done))
            ->log($this->resultHandler, __METHOD__);
    }
}
