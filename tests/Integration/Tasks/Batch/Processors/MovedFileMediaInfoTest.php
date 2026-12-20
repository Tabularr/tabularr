<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Batch\Processors;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Files\InProcessPathAnswerProbe;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchUpkeep;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MediaInfo\MediaInfoReadPoolFactory;
use Tests\Support\MediaInfo\RecordingMediaInfoHistory;
use Tests\Support\MediaInfo\StatisticsWriterReaders;
use Tests\Support\Realtime\RecordingMercurePublisher;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * A file a task moves or renames ends with one read that describes it, whatever the new row held
 * already and whatever the old read was, on the real tables.
 */
final class MovedFileMediaInfoTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const int MTIME = 1_700_000_000;

    private string $folder;

    /** @var list<string> Every error and warning the run logged. */
    private array $problems = [];

    /** @var (\Closure(int): void)|null What another process does to the new row right after the move is recorded. */
    private ?\Closure $betweenTheWrites = null;

    /** @var list<int> The files the reconciler asks to have read. */
    private array $toRead = [];

    protected function setUp(): void
    {
        parent::setUp();
        $logger = self::createStub(LoggerInterface::class);
        foreach (['error', 'warning'] as $level) {
            $logger->method($level)->willReturnCallback(function (string $message): void {
                $this->problems[] = $message;
            });
        }
        $logger->method('log')->willReturnCallback(function (mixed $level, string $message): void {
            if (in_array($level, [LogLevel::Error, LogLevel::Warning], true)) {
                $this->problems[] = $message;
            }
        });
        $this->logger = $logger;
        $this->folder = PathNormalizer::normalize($this->createTemporaryDirectory('moved-mediainfo'));
        mkdir($this->folder . '/Elsewhere');
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '" . \SQLite3::escapeString($this->folder) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (10, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    }

    /**
     * A library scan or the folder watcher can read the file at its new place between the write of
     * the move and the write that hands the old read over, because they are two transactions.
     *
     * @return iterable<string, array{MediaInfoParseSpeed, MediaInfoParseSpeed, MediaInfoParseSpeed}>
     */
    public static function readsOfTheNewRow(): iterable
    {
        yield 'both fast' => [MediaInfoParseSpeed::Fast, MediaInfoParseSpeed::Fast, MediaInfoParseSpeed::Fast];
        yield 'the old read is the detailed one' => [MediaInfoParseSpeed::Standard, MediaInfoParseSpeed::Fast, MediaInfoParseSpeed::Standard];
        yield 'the new read is the detailed one' => [MediaInfoParseSpeed::Fast, MediaInfoParseSpeed::Standard, MediaInfoParseSpeed::Standard];
    }

    #[DataProvider('readsOfTheNewRow')]
    public function testARowAScanFilledMeanwhileEndsWithOneRead(MediaInfoParseSpeed $old, MediaInfoParseSpeed $new, MediaInfoParseSpeed $kept): void
    {
        $id = $this->seedFile($this->folder . '/Old.mkv');
        $this->store($id, $old);
        $this->betweenTheWrites = fn(int $newId) => $this->store($newId, $new);

        $newId = $this->move($this->folder . '/Old.mkv', $this->folder . '/New.mkv', $id);

        self::assertSame([], $this->problems);
        self::assertSame([], $this->toRead);
        self::assertSame([['media_file_id' => $newId, 'parse_speed' => $kept->value]], $this->rows('SELECT media_file_id, parse_speed FROM mediainfo_general_tracks'));
        self::assertSame([['media_file_id' => $newId]], $this->rows('SELECT media_file_id FROM mediainfo_video_tracks'));
        self::assertSame([['media_file_id' => $newId], ['media_file_id' => $newId]], $this->rows('SELECT media_file_id FROM mediainfo_audio_tracks'));
    }

    /** A read of the file as it was while it was still being written to does not stay. */
    public function testAReadOfAnotherSizeAtTheNewRowGives(): void
    {
        $id = $this->seedFile($this->folder . '/Old.mkv');
        $this->store($id, MediaInfoParseSpeed::Fast);
        $this->betweenTheWrites = function (int $newId): void {
            $this->store($newId, MediaInfoParseSpeed::Standard);
            $this->exec('UPDATE mediainfo_general_tracks SET source_size = 4 WHERE media_file_id = ' . $newId);
        };

        $newId = $this->move($this->folder . '/Old.mkv', $this->folder . '/New.mkv', $id);

        self::assertSame([], $this->problems);
        self::assertSame([], $this->toRead);
        self::assertSame([['media_file_id' => $newId, 'source_size' => 5]], $this->rows('SELECT media_file_id, source_size FROM mediainfo_general_tracks'));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function marksOfAFailedRead(): iterable
    {
        yield 'a read that timed out, in another folder' => [MediaInfoGeneral::TIMED_OUT_MISC_VALUE, 'Elsewhere/New.mkv', true];
        yield 'a read that timed out, in its folder' => [MediaInfoGeneral::TIMED_OUT_MISC_VALUE, 'New.mkv', false];
        yield 'a mark from before timeouts were told apart, in another folder' => [MediaInfoGeneral::UNREADABLE_MISC_VALUE, 'Elsewhere/New.mkv', true];
        yield 'a file that is no media, in another folder' => [MediaInfoGeneral::NO_MEDIA_MISC_VALUE, 'Elsewhere/New.mkv', false];
    }

    /**
     * A read that timed out may have been the fault of the drive or the share the file was on, so a
     * file that moved to another folder is read there, as a move read every file before.
     */
    #[DataProvider('marksOfAFailedRead')]
    public function testAReadThatTimedOutDoesNotFollowToAnotherFolder(string $mark, string $to, bool $read): void
    {
        $id = $this->seedFile($this->folder . '/Old.mkv');
        $this->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, misc_json) VALUES (' . $id . ', ' . self::MTIME . ", 5, '" . json_encode([MediaInfoGeneral::UNREADABLE_MISC_KEY => $mark]) . "')");

        $newId = $this->move($this->folder . '/Old.mkv', $this->folder . '/' . $to, $id);

        self::assertSame($read ? [$newId] : [], $this->toRead);
        self::assertSame($read ? [] : [['media_file_id' => $newId]], $this->rows('SELECT media_file_id FROM mediainfo_general_tracks'));
    }

    /** MediaInfo reports the extension and whether it fits the format, so a name with another one is read again. */
    public function testAFileWhoseExtensionChangedIsReadAgain(): void
    {
        $id = $this->seedFile($this->folder . '/Old.avi');
        $this->store($id, MediaInfoParseSpeed::Fast);

        $newId = $this->move($this->folder . '/Old.avi', $this->folder . '/New.mkv', $id);

        self::assertSame([$newId], $this->toRead);
    }

    /** Two files of one size and time that trade names each keep their own read, and neither is read again. */
    public function testTwoFilesThatTradeNamesKeepTheirOwnReads(): void
    {
        $first = $this->seedFile($this->folder . '/A.mkv');
        $second = $this->seedFile($this->folder . '/B.mkv');
        $this->store($first, MediaInfoParseSpeed::Fast, 'Format of A');
        $this->store($second, MediaInfoParseSpeed::Standard, 'Format of B');

        $this->reconcile([[$this->folder . '/A.mkv', $this->folder . '/B.mkv', $first], [$this->folder . '/B.mkv', $this->folder . '/A.mkv', $second]]);

        self::assertSame([], $this->problems);
        self::assertSame([], $this->toRead);
        self::assertSame(
            [['filename' => 'A.mkv', 'format' => 'Format of B'], ['filename' => 'B.mkv', 'format' => 'Format of A']],
            $this->rows('SELECT f.filename, g.format FROM media_files f JOIN mediainfo_general_tracks g ON g.media_file_id = f.id WHERE f.deleted_at IS NULL ORDER BY f.filename'),
        );
        self::assertSame(4, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_audio_tracks'));
    }

    private function store(int $id, MediaInfoParseSpeed $speed, string $format = 'Matroska'): void
    {
        self::assertTrue($this->mediaInfoRows()->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, sourceMtime: self::MTIME, sourceSize: 5, format: $format, videoCount: 1, audioCount: 2, parseSpeed: $speed),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'AVC')],
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC'), new MediaInfoAudio(mediaFileId: $id, format: 'FLAC')],
        ))->isSuccess());
    }

    private function mediaInfoRows(): MediaInfoRepository
    {
        return new MediaInfoRepository($this->main, $this->logger, new ResultHandler($this->logger), $this->factory, self::createStub(ScanExclusionPolicyFactory::class));
    }

    /** Moves the file on disk, has the reconciler record it, and gives the id of its live row. */
    private function move(string $from, string $to, int $id): int
    {
        self::assertTrue(rename($from, $to));
        $this->reconcile([[$from, $to, $id]]);

        $live = $this->rows('SELECT id FROM media_files WHERE deleted_at IS NULL');
        self::assertCount(1, $live);

        return RowCast::int($live[0]['id']);
    }

    /** @param non-empty-list<array{string, string, int}> $moves The old path, the new path, and the row of each file of the batch. */
    private function reconcile(array $moves): void
    {
        $items = array_map(static function (array $move): TaskRunFile {
            $item = new TaskRunFile($move[0]);
            $item->setItemDataValue('__originalPath', $move[0]);
            $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => $move[2], 'media_item_id' => 10]);

            return $item;
        }, $moves);
        $context = new BatchContext($items);
        $history = [];
        foreach ($items as $place => $item) {
            $context->setOutcome($item, (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($moves[$place][1], OutputKind::Move))->build());
            $history[spl_object_id($item)] = ['inputId' => $moves[$place][2], 'outputId' => null];
        }

        $this->toRead = array_values($this->reconciler()->reconcile($items, $context, $history));
    }

    private function reconciler(): OutputFileReconciler
    {
        $results = new ResultHandler($this->logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $mediaInfo = $this->mediaInfoRows();
        $files = new MediaFileRepository($this->main, $this->logger, $this->factory);
        $lifecycle = new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $files);
        $satellites = new MediaManagerSatelliteRepository($this->main, $this->logger, $this->factory, $cache, new MediaIdentityRepository($this->main, $this->logger, $this->factory), $results);
        $cleaner = new RegenerableFileDataCleaner($mediaInfo, $satellites, new MediaServerFileRepository($this->main, $this->factory, $this->logger), $results, $this->logger);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn($this->folder);
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('lineOfMovedFile')->willReturn([10, null]);
        $moves = self::createStub(LoggerInterface::class);
        $moves->method('debug')->willReturnCallback(function (string $message): void {
            // It is logged right after the write of the move, where another process can come between.
            if (preg_match('/^Recorded move old=\d+ new=(\d+)$/', $message, $found) === 1) {
                $this->betweenTheWrites?->__invoke((int) $found[1]);
            }
        });
        $lineage = new ProcessedFileLineageService($lifecycle, $moves, $cleaner, $results, self::createStub(EdgeHashReader::class), $registrar, $titles, new RecordingMediaInfoHistory(), self::createStub(MediaIdentityRepository::class));
        $releases = self::createStub(MediaFileReleaseRepository::class);
        $releases->method('carryOverAndMerge')->willReturn(Result::successWithInt(0, '', LogLevel::Debug));

        return new OutputFileReconciler($lineage, $files, $lifecycle, self::createStub(LiveFileRegistrar::class), $cleaner, $this->service($mediaInfo, $results), $titles, $satellites, $results, $this->logger, self::createStub(PlexmatchUpkeep::class), $releases);
    }

    private function service(MediaInfoRepository $mediaInfo, ResultHandler $results): MediaInfoService
    {
        $policy = self::createStub(ScanExclusionPolicy::class);
        $exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $exclusions->method('current')->willReturn($policy);

        return new MediaInfoService(
            new SystemMonotonicClock(),
            self::createStub(Config::class),
            $this->logger,
            $results,
            $mediaInfo,
            self::createStub(MediaInfoJsonParser::class),
            self::createStub(CommandRunner::class),
            MediaInfoReadPoolFactory::reading(self::createStub(Config::class), $this->logger),
            ToolPaths::offPath(),
            self::createStub(FfprobeFallbackProber::class),
            $exclusions,
            new PathAnswerWait(new InProcessPathAnswerProbe(), $this->logger),
            new \Tests\Support\Files\FixedHeldFileProbe(),
            new RecordingMercurePublisher(),
            StatisticsWriterReaders::off(self::createStub(CommandRunner::class)),
        );
    }

    /** Writes the file and its live row, and gives the row's id. */
    private function seedFile(string $path): int
    {
        file_put_contents($path, 'video');
        touch($path, self::MTIME);
        $this->exec(sprintf(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, '%s', '%s', '%s', 5, %d, '2026-01-01 00:00:00')",
            \SQLite3::escapeString($path),
            \SQLite3::escapeString(basename($path)),
            pathinfo($path, PATHINFO_EXTENSION),
            self::MTIME,
        ));

        return (int) $this->db->querySingle('SELECT last_insert_rowid()');
    }
}
