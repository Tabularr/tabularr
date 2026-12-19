<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleChecks\BazarrSpeechSync;
use App\Tasks\SubtitleChecks\SpeechCheckFollowUp;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;

/**
 * A subtitle is a reference for the timing check of the others only once a check against the
 * audio found it in sync, so the end of a check of any subtitle of a video makes the comparisons
 * of every row of that video again and reads those rows again, the rows of subtitles that are not
 * on the list included.
 */
final class SpeechCheckFollowUpTest extends TestCase
{
    public function testACheckOfASubtitleOffTheListReadsEveryRowOfItsVideoAgain(): void
    {
        $rows = [self::listing(8, 'Movie (2020).en.srt'), self::listing(9, 'Movie (2020).en.forced.srt')];
        $comparisons = $this->createMock(SubtitleComparisonRepository::class);
        $comparisons->expects(self::once())->method('deleteOfVideo')->with(30)->willReturn(Result::success());
        $checks = $this->createMock(SubtitleChecks::class);
        $checks->expects(self::once())->method('listingsOfVideos')->with([30])->willReturn(Result::successWithArray($rows));
        $reads = $this->createMock(NewSubtitleReads::class);
        $reads->expects(self::once())->method('readRows')->with($rows)->willReturn([]);
        $notifier = $this->createMock(NewSubtitlesNotifier::class);
        $notifier->expects(self::once())->method('subtitlesRead')->with([8, 9], true);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturn(Result::success());

        // The file the check found in sync is beside the video, and no row of the list is its own.
        $reference = new SpeechCheckSubject(30, '100:200', 'en', '/media/movies/Movie (2020).en.hi.srt', '10:20');
        (new SpeechCheckFollowUp($checks, $reads, $notifier, $comparisons, $publisher, $handler, new BazarrSpeechSync(self::createStub(Config::class), self::createStub(TaskHandler::class), new TaskRegistry(), $handler, $logger)))
            ->after([new SpeechCheckRow('file:ref', $reference, 1, false, '2026-12-12 10:00:00', SpeechCheckExamples::late(40))]);
    }

    private static function listing(int $id, string $name): NewSubtitleListing
    {
        return new NewSubtitleListing($id, 100 + $id, null, $name, '/media/movies/' . $name, NewSubtitleSource::Scan, NewSubtitleReason::New, '2026-12-12 09:00:00', null, 1, 'Movie', 2020, 'movie', null, null);
    }
}
