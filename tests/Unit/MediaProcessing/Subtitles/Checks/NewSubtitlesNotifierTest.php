<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleLinks;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Realtime\Mercure\Events\NewSubtitlesChangedEvent;
use App\Realtime\Mercure\Events\NewSubtitlesReadEvent;
use App\Realtime\Mercure\Events\SubtitleArrivedEvent;
use App\Realtime\Mercure\Events\SubtitleRequestFailedEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use PHPUnit\Framework\TestCase;

/**
 * The notifier tells every open page that the New Subtitles page changed, and raises the toast
 * of a subtitle Bazarr downloaded with its sentence and both addresses.
 */
final class NewSubtitlesNotifierTest extends TestCase
{
    /** @var list<array{string, MercureEvent}> */
    private array $published = [];

    public function testABazarrDownloadRaisesTheToastWithItsSentenceAndAddresses(): void
    {
        $this->notifier([self::listing(7, 'EN')])->bazarrDownloaded(7);

        self::assertCount(1, $this->published);
        [$topic, $event] = $this->published[0];
        self::assertSame(MercureTopics::tasks(), $topic);
        self::assertInstanceOf(SubtitleArrivedEvent::class, $event);
        $data = $event->toArray();
        self::assertSame('Bazarr downloaded English subtitles for Copper Valley (2019), Season 2, Episode 3.', $data['message']);
        self::assertSame('/new-subtitles?review=7', $data['review_url']);
        self::assertSame('/new-subtitles', $data['list_url']);
        self::assertNotSame('', $data['id']);
    }

    public function testEachToastCarriesItsOwnIdSoAReplayIsToldApart(): void
    {
        $notifier = $this->notifier([self::listing(7, 'EN')]);
        $notifier->bazarrDownloaded(7);
        $notifier->bazarrDownloaded(7);

        self::assertNotSame($this->published[0][1]->toArray()['id'], $this->published[1][1]->toArray()['id']);
    }

    /** The rows Read New Subtitles read are named to the open pages, and an empty batch tells nobody. */
    public function testTheRowsReadNewSubtitlesReadAreNamed(): void
    {
        $notifier = $this->notifier([]);
        $notifier->subtitlesRead([]);
        $notifier->subtitlesRead([4, 9]);

        self::assertCount(1, $this->published);
        self::assertSame(MercureTopics::tasks(), $this->published[0][0]);
        self::assertInstanceOf(NewSubtitlesReadEvent::class, $this->published[0][1]);
        self::assertSame([4, 9], $this->published[0][1]->toArray()['rows']);
        self::assertFalse($this->published[0][1]->toArray()['checked']);
    }

    /** The rows read again after a check against the speech ended say so, so a page draws every one of them again. */
    public function testTheRowsReadAfterACheckSayACheckEnded(): void
    {
        $this->notifier([])->subtitlesRead([4, 9], checked: true);

        self::assertTrue($this->published[0][1]->toArray()['checked']);
    }

    public function testARowThatIsGoneRaisesNoToast(): void
    {
        $this->notifier([])->bazarrDownloaded(7);

        self::assertSame([], $this->published);
    }

    public function testAFailedRequestRaisesAToastWithItsSentenceAndAnIdOfItsOwn(): void
    {
        $notifier = $this->notifier([]);
        $notifier->requestFailed('Bazarr did not take the sync. Bazarr did not answer.');
        $notifier->requestFailed('Bazarr did not take the sync. Bazarr did not answer.');

        self::assertCount(2, $this->published);
        [$topic, $event] = $this->published[0];
        self::assertSame(MercureTopics::tasks(), $topic);
        self::assertInstanceOf(SubtitleRequestFailedEvent::class, $event);
        self::assertSame('Bazarr did not take the sync. Bazarr did not answer.', $event->toArray()['message']);
        self::assertNotSame('', $event->toArray()['id']);
        self::assertNotSame($event->toArray()['id'], $this->published[1][1]->toArray()['id']);
    }

    public function testAChangeTellsThePagesTheWaitingCount(): void
    {
        $this->notifier([])->changed();

        self::assertInstanceOf(NewSubtitlesChangedEvent::class, $this->published[0][1]);
    }

    /** A change names the rows a person marked as checked and those they ignored, so other pages draw each in its place. */
    public function testAChangeNamesTheRowsCheckedAndTheRowsIgnored(): void
    {
        $this->notifier([])->changed([4], [5, 6]);

        $payload = $this->published[0][1]->toArray();
        self::assertSame([3, [4], [5, 6]], [$payload['count'], $payload['checked'], $payload['ignored'] ?? null]);
    }

    /** @param list<NewSubtitleListing> $listings */
    private function notifier(array $listings): NewSubtitlesNotifier
    {
        $checks = self::createStub(SubtitleChecks::class);
        $checks->method('listingsByIds')->willReturn(Result::successWithArray($listings));
        $checks->method('waitingCount')->willReturn(Result::successWithInt(3));
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            $this->published[] = [$topic, $event];

            return Result::success();
        });
        $links = new class implements NewSubtitleLinks {
            public function page(): string
            {
                return '/new-subtitles';
            }

            public function review(int $newSubtitleId): string
            {
                return '/new-subtitles?review=' . $newSubtitleId;
            }
        };

        return new NewSubtitlesNotifier($checks, $publisher, new LanguageUtils(), $links, new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private static function listing(int $id, string $language): NewSubtitleListing
    {
        return new NewSubtitleListing($id, 16, null, 'Copper Valley - S02E03.en.srt', '/media/Copper Valley - S02E03.en.srt', NewSubtitleSource::Bazarr, NewSubtitleReason::New, '2026-11-28 10:00:00', null, 1, 'Copper Valley', 2019, 'series', 2, 3, language: $language);
    }
}
