<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaInfo\MediaInfoReadPoolFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * The two halves of the unusable-row fix, together, because either alone does nothing.
 *
 *  The bug being closed is subtle enough to be worth restating. A mediainfo probe that
 * reads nothing still *succeeds*: exit 0, a well-formed General track carrying a version,
 * a file size and the file's dates, and no content whatsoever. The row it writes therefore
 * has `source_size`/`source_mtime` matching the file perfectly, because the file is fine,
 * mediainfo simply could not read it.
 *
 * That combination defeats both guards at once. `getLiveMediaFileIdsWithoutMediaInfo()`
 * re-queues the file, and then the freshness check skips it as up to date, so the queueing
 * has no effect at all. On the reference library 365 files sat in exactly that state: 319
 * MP3s with ID3v2 tags up to 17.8 MB, permanently undescribed.
 *
 * So the fix is: an unusable row counts as STALE (this file's first half), which gives the
 * ffprobe fallback something to be reached from (the second half). Neither is useful
 * without the other, and both are asserted here.
 */
final class MediaInfoUnusableRowRecoveryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int MEDIA_FILE_ID = 4242;

    /** A real file so the service's own stat read matches what the cached row claims. */
    private function tempFile(): string
    {
        $path = $this->createTemporaryDirectory('unusable-row') . '/unusable-row.mp3';
        file_put_contents($path, 'not really an mp3, but it has a size and an mtime');

        return $path;
    }

    /** The row mediainfo leaves behind for a file it cannot read. */
    private function unusableGeneral(string $path): MediaInfoGeneral
    {
        return new MediaInfoGeneral(
            mediaFileId     : self::MEDIA_FILE_ID,
            sourceMtime     : (int) filemtime($path),
            sourceSize      : (int) filesize($path),
            mediainfoVersion: '23.11',
            fileExtension   : 'mp3',
            fileSize        : (int) filesize($path),
        );
    }

    private function usableGeneral(string $path): MediaInfoGeneral
    {
        return new MediaInfoGeneral(
            mediaFileId     : self::MEDIA_FILE_ID,
            sourceMtime     : (int) filemtime($path),
            sourceSize      : (int) filesize($path),
            mediainfoVersion: '23.11',
            audioCount      : 1,
            format          : 'MPEG Audio',
            duration        : 250.3,
        );
    }

    /**
     * @param MediaInfoGeneral|null $cached What findGeneralByMediaFileId() returns.
     * @return array{MediaInfoService, MediaInfoRepository&MockObject}
     */
    private function service(
        ?MediaInfoGeneral $cached,
        FfprobeFallbackProber $fallback,
        bool $hasTrackRows = false,
        ?MediaInfoRecord $parsed = null,
    ): array {
        $repository = $this->createMock(MediaInfoRepository::class);
        // A cache MISS is Result::success() with no value. Not a null-valued object
        // Result, which the factory refuses. Mirrors findGeneralByMediaFileId().
        $repository->method('findGeneralByMediaFileId')
            ->willReturn($cached === null ? Result::success() : Result::successWithObject($cached));
        $repository->method('hasAnyTrackOrMusicRow')->willReturn($hasTrackRows);
        $repository->method('replaceRecord')->willReturn(Result::success());

        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(1);

        // A successful mediainfo run producing whatever the test wants parsed.
        $commandRunner = self::createStub(CommandRunner::class);
        $commandRunner->method('runWithTimeout')->willReturn(Result::success());
        $commandRunner->method('output')->willReturn('{"media":{"track":[{"@type":"General"}]}}');

        $parser = self::createStub(MediaInfoJsonParser::class);
        $parser->method('parse')->willReturn(
            $parsed ?? new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: self::MEDIA_FILE_ID)),
        );

        $service = new MediaInfoService(
            new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $repository,
            $parser,
            $commandRunner,
            // The pool is final, and a real one is harmless here because one configured read
            // at a time keeps every path in this file serial.
            MediaInfoReadPoolFactory::reading(self::createStub(Config::class), self::createStub(LoggerInterface::class)),
            ToolPaths::offPath(),
            $fallback,
            self::createStub(ScanExclusionPolicyFactory::class),
            new \App\Core\Files\PathAnswerWait(new \App\Core\Files\InProcessPathAnswerProbe(), self::createStub(\App\Core\Logging\LoggerInterface::class)),
            new \Tests\Support\Files\FixedHeldFileProbe(),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );

        return [$service, $repository];
    }

    /** A fallback that must never be consulted. */
    private function fallbackNeverCalled(): FfprobeFallbackProber
    {
        $fallback = $this->createMock(FfprobeFallbackProber::class);
        $fallback->expects($this->never())->method('probe');

        return $fallback;
    }

    private function taskRunFile(string $path): TaskRunFile
    {
        return self::createConfiguredStub(TaskRunFile::class, ['getRealPath' => $path]);
    }

    // ------------------------------------------------------- half one: staleness

    /**
     *  The regression that made all 365 rows permanent. Same size, same mtime, but the
     * row describes nothing, so it must be re-probed rather than trusted.
     */
    public function testAnUnusableCachedRowIsTreatedAsStaleDespiteMatchingStats(): void
    {
        $path = $this->tempFile();
        $recovered = new MediaInfoRecord(general: $this->usableGeneral($path));

        $fallback = $this->createMock(FfprobeFallbackProber::class);
        $fallback->expects($this->once())
            ->method('probe')
            ->willReturn(Result::successWithObject($recovered));

        [$service, $repository] = $this->service($this->unusableGeneral($path), $fallback);
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        // The row is regenerated, so it must be written back.
        $repository->expects($this->once())->method('replaceRecord')->willReturn(Result::success());
        $repository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($recovered));

        $result = $service->getMediaInfo($this->taskRunFile($path));

        self::assertFalse($result->isFailure());
    }

    /**
     * The counterweight. A row that describes something real is fresh, nothing is
     * re-probed, and. Asserted explicitly, because this is where the cost lives.
     * Ffprobe is never invoked. It costs ~43 ms/file against mediainfo's ~13 ms and
     * cannot be batched, so a fallback that fired speculatively would be a library-wide
     * slowdown.
     */
    public function testAUsableCachedRowIsStillFreshAndNeverReachesFfprobe(): void
    {
        $path = $this->tempFile();
        $cachedRecord = new MediaInfoRecord(general: $this->usableGeneral($path));

        [$service, $repository] = $this->service($this->usableGeneral($path), $this->fallbackNeverCalled());
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        $repository->expects($this->never())->method('replaceRecord');
        $repository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($cachedRecord));

        self::assertFalse($service->getMediaInfo($this->taskRunFile($path))->isFailure());
    }

    /**
     * The General row's counters are its own values and can read zero while real track
     * rows exist. The SQL predicate asks the track tables for exactly this reason, and so
     * must the freshness check. Otherwise a file with tracks but zero counters is
     * re-probed on every scan forever.
     */
    public function testARowWithZeroCountersButRealTrackRowsIsFresh(): void
    {
        $path = $this->tempFile();
        $record = new MediaInfoRecord(general: $this->unusableGeneral($path));

        [$service, $repository] = $this->service(
            $this->unusableGeneral($path),
            $this->fallbackNeverCalled(),
            hasTrackRows: true,
        );
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        $repository->expects($this->never())->method('replaceRecord');
        $repository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($record));

        self::assertFalse($service->getMediaInfo($this->taskRunFile($path))->isFailure());
    }

    /**
     * A row already marked unreadable by every prober is deliberately fresh. Without this
     * the 45 non-media rows in `media_files` (`.txt`, `.lnk`, `.rar`) would be put through
     * BOTH probers on every scan for a verdict that cannot change.
     */
    public function testARowMarkedUnreadableByEveryProberIsLeftAlone(): void
    {
        $path = $this->tempFile();
        $marked = $this->unusableGeneral($path)->withUnreadableMarker();
        $record = new MediaInfoRecord(general: $marked);

        [$service, $repository] = $this->service($marked, $this->fallbackNeverCalled());
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        $repository->expects($this->never())->method('replaceRecord');
        $repository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($record));

        self::assertFalse($service->getMediaInfo($this->taskRunFile($path))->isFailure());
    }

    // ------------------------------------------------------- half two: the fallback

    public function testAnEmptyParseIsReplacedByTheFfprobeRecordBeforeItIsPersisted(): void
    {
        $path = $this->tempFile();
        $recovered = new MediaInfoRecord(general: $this->usableGeneral($path));

        $fallback = $this->createMock(FfprobeFallbackProber::class);
        $fallback->expects($this->once())->method('probe')->willReturn(Result::successWithObject($recovered));

        [$service, $repository] = $this->service(null, $fallback);
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        $repository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($recovered));

        // The ffprobe record is what reaches the database. Not mediainfo's empty one.
        $repository->expects($this->once())
            ->method('replaceRecord')
            ->with(self::callback(static fn(MediaInfoRecord $r): bool
                => $r->general?->format === 'MPEG Audio' && !$r->describesNoContent()))
            ->willReturn(Result::success());

        self::assertFalse($service->getMediaInfo($this->taskRunFile($path))->isFailure());
    }

    /**
     * When ffprobe cannot help either, the file takes the unreadable verdict: a marked row,
     * so the pair is never asked again, and a warning for the caller to log once.
     */
    public function testWhenNoProberSucceedsTheRowIsPersistedCarryingTheUnreadableMarker(): void
    {
        $path = $this->tempFile();

        $fallback = $this->createMock(FfprobeFallbackProber::class);
        $fallback->expects($this->once())
            ->method('probe')
            ->willReturn(Result::invalidMetadataFailure('ffprobe read no content either'));

        [$service, $repository] = $this->service(null, $fallback);
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        $repository->method('findRecordByMediaFileId')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(general: $this->unusableGeneral($path))));

        $repository->expects($this->once())
            ->method('replaceRecord')
            ->with(self::callback(static fn(MediaInfoRecord $r): bool
                => $r->general?->hasUnreadableMarker() === true))
            ->willReturn(Result::success());

        // The verdict row is written, and the read reports the file as unreadable.
        $result = $service->getMediaInfo($this->taskRunFile($path));
        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
    }

    /**
     * A healthy mediainfo parse must not consult ffprobe at all. The guard that keeps the
     * fallback free on a library where all but 80 of 138,000 rows are fine.
     */
    public function testAHealthyMediaInfoParseNeverReachesFfprobe(): void
    {
        $path = $this->tempFile();
        $good = new MediaInfoRecord(general: $this->usableGeneral($path));

        [$service, $repository] = $this->service(
            null,
            $this->fallbackNeverCalled(),
            parsed: $good,
        );
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        $repository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($good));
        $repository->expects($this->once())
            ->method('replaceRecord')
            ->with(self::callback(static fn(MediaInfoRecord $r): bool
                => $r->general?->hasUnreadableMarker() === false))
            ->willReturn(Result::success());

        self::assertFalse($service->getMediaInfo($this->taskRunFile($path))->isFailure());
    }

    /**
     * An OptimFROG file, which MediaInfo answers only with its size and ffprobe refuses, is stored
     * from its own header and its APEv2 tag, with no ffprobe read and no unreadable verdict, so it
     * shows its length, sound, and tags as every other song does.
     */
    public function testAnOptimFrogFileIsStoredFromItsHeaderAndNeverReachesFfprobe(): void
    {
        $path = $this->createTemporaryDirectory('optimfrog') . '/01 Song.ofr';
        $audio = (string) hex2bin('4f46522011000000fc170a000000030144ac000082250a6400') . 'HEAD' . str_repeat("\x5a", 167_705);
        file_put_contents($path, $audio . self::apeTag([
            'Title' => 'A Song', 'Artist' => 'A Band', 'Album' => 'An Album', 'Track' => '1/9',
            'Year' => '2016', 'REPLAYGAIN_TRACK_GAIN' => '-6.10 dB',
        ]));

        [$service, $repository] = $this->service(null, $this->fallbackNeverCalled(), parsed: new MediaInfoRecord(general: new MediaInfoGeneral(
            mediaFileId: self::MEDIA_FILE_ID,
            fileExtension: 'ofr',
            fileSize: (int) filesize($path),
        )));
        $repository->method('findLiveMediaFileByPath')->willReturn([
            'id' => self::MEDIA_FILE_ID, 'file_path' => $path,
            'file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path),
        ]);
        $stored = null;
        $repository->expects($this->once())
            ->method('replaceRecord')
            ->with(self::callback(static function (MediaInfoRecord $record) use (&$stored): bool {
                $stored = $record;

                return true;
            }))
            ->willReturn(Result::success());
        $repository->method('findRecordByMediaFileId')->willReturnCallback(static function () use (&$stored): Result {
            return $stored instanceof MediaInfoRecord ? Result::successWithObject($stored) : Result::success();
        });

        self::assertTrue($service->getMediaInfo($this->taskRunFile($path))->isSuccess());
        self::assertInstanceOf(MediaInfoRecord::class, $stored);
        $general = $stored->general;
        self::assertNotNull($general);
        self::assertFalse($general->hasUnreadableMarker());
        self::assertSame('OptimFROG', $general->format);
        self::assertSame(1, $general->audioCount);
        self::assertEqualsWithDelta(7.5, (float) $general->duration, 0.000_001);
        self::assertSame('OptimFROG 5.100', $general->encodedLibrary);
        $track = $stored->audioTracks[0] ?? null;
        self::assertNotNull($track);
        self::assertSame(['OptimFROG', 2, 44_100, 16, 'Lossless', 167_734], [$track->format, $track->channels, $track->samplingRate, $track->bitDepth, $track->compressionMode, $track->streamSize]);
        self::assertSame(178_916, $track->bitRate);
        self::assertTrue($track->hasReplayGain);
        self::assertSame(['A Song', 'An Album', 1, 9, '2016'], [$stored->music?->trackTitle, $stored->music?->album, $stored->music?->trackPosition, $stored->music?->trackPositionTotal, $stored->music?->recordedDate]);
        self::assertSame('A Band', $stored->music?->performer);
    }

    /**
     * An APEv2 tag with a header and a footer, as the OptimFROG tools and Tabularr write it.
     *
     * @param array<string, string> $items
     */
    private static function apeTag(array $items): string
    {
        $body = '';
        foreach ($items as $key => $value) {
            $body .= pack('VV', strlen($value), 0) . $key . "\0" . $value;
        }
        $size = strlen($body) + 32;

        return 'APETAGEX' . pack('VVVV', 2000, $size, count($items), 0xA0000000) . str_repeat("\0", 8)
            . $body
            . 'APETAGEX' . pack('VVVV', 2000, $size, count($items), 0x80000000) . str_repeat("\0", 8);
    }
}
