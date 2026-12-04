<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleArrival;
use App\MediaProcessing\Subtitles\Checks\SubtitleArrivalKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Tasks\SubtitleChecks\BazarrSubtitleArrivals;
use PHPUnit\Framework\TestCase;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Bazarr hook's report of the subtitle Bazarr wrote, which registers a subtitle Tabularr
 * does not hold yet and raises the toast of the download when the subtitle waits. What the
 * store of checks does with it is proved by its own suite, `SubtitleChecksTest`, on a real
 * database, and the registration with the run's by `BazarrSubtitleRegistrationTest`.
 */
final class BazarrSubtitleArrivalsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TITLE = '/media/Show';

    private string $path = '';

    protected function setUp(): void
    {
        $this->path = PathNormalizer::normalize($this->createTemporaryDirectory('bazarr-arrivals')) . '/Show - S01E02.en.srt';
        file_put_contents($this->path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
    }

    /**
     * @param array<string, mixed>|null $row the row the registrar answers, found or inserted
     * @param Result<SubtitleArrival>|null $arrival
     */
    private function arrivals(?array $row, ?Result $arrival, int $notices, string $titlePath = self::TITLE, int $registers = 1, bool $insideLibrary = true): BazarrSubtitleArrivals
    {
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects(self::exactly($registers))->method('register')->with($this->path, $titlePath)->willReturn($row);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn($titlePath);
        $checks = $this->createMock(SubtitleChecks::class);
        $checks->expects($arrival === null ? self::never() : self::once())->method('subtitleArrived')
            ->with(41, NewSubtitleSource::Bazarr)->willReturn($arrival ?? Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Ignored)));
        $checks->method('holdsVideoOf')->willReturn(Result::successWithBool(true));
        $notifier = $this->createMock(NewSubtitlesNotifier::class);
        $notifier->expects(self::exactly($notices))->method('changed');
        $notifier->expects(self::exactly($notices))->method('bazarrDownloaded')->with(7);

        $guard = $insideLibrary ? LibraryPathGuardFactory::withRoots([dirname($this->path)]) : LibraryPathGuardFactory::empty();

        return new BazarrSubtitleArrivals($registrar, $titles, $checks, $notifier, new ResultHandler(self::createStub(LoggerInterface::class)), $guard, self::createStub(LoggerInterface::class), self::createStub(\App\Library\RecentChanges\ChangeScanQueue::class));
    }

    public function testAnUpgradeOverAKnownFileWaitsTellsThePagesAndRaisesItsToast(): void
    {
        $arrivals = $this->arrivals(['media_file_id' => 41], Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Waiting, 7)), 1);

        self::assertTrue($arrivals->written($this->path));
    }

    /**
     * A subtitle at a path no scan has read is registered by the hook, whatever task the
     * trigger runs, because a task that runs on the video never registers it.
     */
    public function testASubtitleTabularrDoesNotHoldIsRegisteredAndWaits(): void
    {
        $arrivals = $this->arrivals(['media_file_id' => 41], Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Waiting, 7)), 1);

        self::assertTrue($arrivals->written($this->path));
    }

    /** A subtitle outside every library gets no row, so nothing reaches the page. */
    public function testASubtitleOutsideEveryLibraryIsNotReported(): void
    {
        self::assertFalse($this->arrivals(null, null, 0, '')->written($this->path));
    }

    /** A path a request spells out of every library is refused before the registrar or the disk is asked. */
    public function testAPathTheGuardRefusesReachesNeitherTheRegistrarNorTheStore(): void
    {
        self::assertFalse($this->arrivals(null, null, 0, registers: 0, insideLibrary: false)->written($this->path));
    }

    /** A file that is no subtitle is not the subtitle Bazarr wrote, so nothing is registered for it. */
    public function testAFileThatIsNoSubtitleIsNotRegistered(): void
    {
        $video = dirname($this->path) . '/Show - S01E02.mkv';
        file_put_contents($video, 'video');

        self::assertFalse($this->arrivals(null, null, 0, registers: 0)->written($video));
    }

    /** A path where no file is gets no row, because a row would name a file no scan can find. */
    public function testAMissingSubtitleIsNeitherRegisteredNorReported(): void
    {
        unlink($this->path);

        self::assertFalse($this->arrivals(null, null, 0, registers: 0)->written($this->path));
    }

    /** The same content written again keeps its row, which needs no word to the pages. */
    public function testASubtitleTheStoreFollowsTellsNoPage(): void
    {
        $arrivals = $this->arrivals(['media_file_id' => 41], Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Followed, 7)), 0);

        self::assertFalse($arrivals->written($this->path));
    }

    /**
     * Bazarr can call the hook twice for one download. The second call finds the row waiting as
     * the first left it, so the subtitle still waits and nothing is said again.
     */
    public function testADownloadReportedAgainRaisesNoSecondToast(): void
    {
        $arrivals = $this->arrivals(['media_file_id' => 41], Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Waiting, 7, changed: false)), 0);

        self::assertTrue($arrivals->written($this->path));
    }

    /** Bazarr names the pictures of a VobSub download, and the hook registers the index, by which the page lists the pair. */
    public function testThePicturesOfAVobSubDownloadRegisterTheirIndex(): void
    {
        $pictures = dirname($this->path) . '/Show - S01E02.en.sub';
        file_put_contents($pictures, 'pictures');
        $this->path = dirname($this->path) . '/Show - S01E02.en.idx';
        file_put_contents($this->path, 'index');

        self::assertTrue($this->arrivals(['media_file_id' => 41], Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Waiting, 7)), 1)->written($pictures));
    }

    /** A store that cannot read the file logs it, and the hook answers Bazarr as before. */
    public function testAFailureChangesNothingForTheCaller(): void
    {
        $arrivals = $this->arrivals(['media_file_id' => 41], Result::fileSystemFailure('Could not read the subtitle file to hash it.'), 0);

        self::assertFalse($arrivals->written($this->path));
    }
}
