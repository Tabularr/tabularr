<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Services\StatisticsWriterReader;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\System\StatisticsWriterBackfillDuty;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/System/StatisticsWriterBackfillDuty.php
 *
 * 742 1 STATISTICS-WRITER-KEPT: the files a library held before Tabularr kept the writer of their
 * statistics tags get it in the background, with the bitrate it gives, newest first, never while a
 * library scan runs or waits, and never for a file that changed on disk since its MediaInfo was read.
 * The figures are `pe-of-ff` of 735's item 5 on lab guest 1433, an FFmpeg encode whose tags
 * mkvpropedit refreshed, which read 2,118 kbps for a 1,984 kbps stream.
 */
final class StatisticsWriterBackfillDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string MKVPROPEDIT = "mkvpropedit v82.0 ('I'm The President') 64-bit";

    private MainDatabase $main;

    private SqliteConnection $db;

    private SettableMonotonicClock $clock;

    private string $folder;

    private bool $scanning = false;

    /** @var list<string> */
    private array $reads = [];

    /** @var Result<string>|null */
    private ?Result $answer = null;

    /** How many reads at once MediaInfo Workers allows. */
    private int $workers = 1;

    /** @var list<array{int, int}> How many files each call of readMany() was given, and how many at once it allowed. */
    private array $groups = [];

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('statistics-writer-backfill');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->folder);
        $logger = new SpyLogger();
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        $this->clock = new SettableMonotonicClock();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAFileWhoseTagsMkvpropeditRefreshedGetsItsWriterAndItsOwnBitrate(): void
    {
        $this->file(1, 'Lavf60.16.100');
        $this->file(2, 'mkvmerge v82.0 64-bit');
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isNoOp(), 'the first look waits for the runner to settle');
        self::assertSame([], $this->reads);
        $this->clock->advance(StatisticsWriterBackfillDuty::FIRST_LOOK_SECONDS);

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([$this->path(1)], $this->reads, 'a file mkvmerge wrote needs no read');
        self::assertSame([self::MKVPROPEDIT, 1_985_571, null], $this->stored(1));
        self::assertSame([null, 3_071_294, null], $this->stored(2));
        self::assertFalse($duty->hasBacklog());

        self::assertFalse($duty->tick()->isFailure());
        self::assertCount(1, $this->reads, 'no file needs the name, so the duty rests');
        self::assertSame(StatisticsWriterBackfillDuty::REST_SECONDS, $duty->secondsUntilNextTick());
    }

    public function testTheDutyWaitsWhileALibraryScanRunsOrWaits(): void
    {
        $this->file(1, 'Lavf60.16.100');
        $duty = $this->duty();
        $this->clock->advance(StatisticsWriterBackfillDuty::FIRST_LOOK_SECONDS);
        $this->scanning = true;

        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame([], $this->reads);
        self::assertSame(StatisticsWriterBackfillDuty::SCAN_WAIT_SECONDS, $duty->secondsUntilNextTick());

        $this->scanning = false;
        $this->clock->advance(StatisticsWriterBackfillDuty::SCAN_WAIT_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([self::MKVPROPEDIT, 1_985_571, null], $this->stored(1));
    }

    public function testAFileThatChangedOnDiskOrWhoseReadFailedKeepsItsFigureUntilTheNextLook(): void
    {
        $this->file(1, 'Lavf60.16.100');
        $this->file(2, 'Lavf60.16.100', onDisk: false);
        $this->file(3, 'Lavf60.16.100');
        touch($this->path(3), 1_700_000_999);
        $duty = $this->duty();
        $this->clock->advance(StatisticsWriterBackfillDuty::FIRST_LOOK_SECONDS);
        $this->answer = Result::commandFailure('ffprobe timed out');

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([$this->path(1)], $this->reads, 'a gone or changed file is not read, the newest first');
        foreach ([1, 2, 3] as $id) {
            self::assertSame([null, 2_117_488, 'file_copied'], $this->stored($id));
        }
        self::assertTrue($duty->tick()->isNoOp());
        self::assertCount(1, $this->reads, 'the files passed by wait for the next look');
        self::assertSame(StatisticsWriterBackfillDuty::REST_SECONDS, $duty->secondsUntilNextTick());

        $this->answer = null;
        $this->clock->advance(StatisticsWriterBackfillDuty::REST_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([$this->path(1), $this->path(1)], $this->reads);
        self::assertSame([self::MKVPROPEDIT, 1_985_571, null], $this->stored(1));
    }

    public function testAReadThatFindsNoWriterIsAnAnswerThatKeepsTheFigure(): void
    {
        $this->file(1, 'Lavf60.16.100');
        $duty = $this->duty();
        $this->clock->advance(StatisticsWriterBackfillDuty::FIRST_LOOK_SECONDS);
        $this->answer = Result::successWithString('');

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(['', 2_117_488, 'file_copied'], $this->stored(1));
        $this->clock->advance(StatisticsWriterBackfillDuty::REST_SECONDS);
        $first = $duty->tick();
        $second = $duty->tick();
        self::assertFalse($first->isFailure() || $second->isFailure());
        self::assertCount(1, $this->reads, 'the file is not read again');
    }

    /**
     * The duty reads as many files at once as MediaInfo Workers
     * allows a library scan's MediaInfo reads, newest first, and stores each answer.
     */
    public function testTheDutyReadsAsManyFilesAtOnceAsMediaInfoWorkersAllows(): void
    {
        foreach ([1, 2, 3, 4, 5] as $id) {
            $this->file($id, 'Lavf60.16.100');
        }
        $this->workers = 2;
        $duty = $this->duty();
        $this->clock->advance(StatisticsWriterBackfillDuty::FIRST_LOOK_SECONDS);

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([[2, 2], [2, 2], [1, 2]], $this->groups);
        self::assertSame([$this->path(5), $this->path(4), $this->path(3), $this->path(2), $this->path(1)], $this->reads);
        foreach ([1, 2, 3, 4, 5] as $id) {
            self::assertSame([self::MKVPROPEDIT, 1_985_571, null], $this->stored($id));
        }
    }

    /** A run gives a file it moves a new row above the one the duty began with, and the file waits on there. */
    public function testAFileThatMovesWhileTheDutyWorksIsReadBeforeItRests(): void
    {
        $this->file(1, 'Lavf60.16.100');
        $this->file(2, 'Lavf60.16.100');
        $duty = $this->duty();
        $this->clock->advance(StatisticsWriterBackfillDuty::FIRST_LOOK_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        $this->file(3, 'Lavf60.16.100');

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([$this->path(2), $this->path(1), $this->path(3)], $this->reads);
        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame(StatisticsWriterBackfillDuty::REST_SECONDS, $duty->secondsUntilNextTick());
    }

    private function duty(): StatisticsWriterBackfillDuty
    {
        $logger = new SpyLogger();
        $exclusions = new class extends ScanExclusionPolicyFactory {
            public function __construct() {}

            #[Override]
            public function current(): ScanExclusionPolicy
            {
                return ScanExclusionPolicy::none();
            }
        };
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($this->scanning));
        $reader = self::createStub(StatisticsWriterReader::class);
        $reader->method('readMany')->willReturnCallback($this->readMany(...));
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn($this->workers);

        return new StatisticsWriterBackfillDuty(
            new MediaInfoRepository($this->main, $logger, new ResultHandler($logger), new SqliteRunnerFactory(), $exclusions),
            $config,
            $reader,
            $scans,
            ProbeGuardFactory::probesEverything(),
            $this->clock,
            new ResultHandler($logger),
            $logger,
        );
    }

    /**
     * The reader's readMany(), which notes each group and its files and answers each with
     * {@see $answer}, or mkvpropedit.
     *
     * @param array<int, string> $paths
     * @return array<int, Result<string>>
     */
    private function readMany(array $paths, int $atOnce): array
    {
        $this->groups[] = [count($paths), $atOnce];
        $answers = [];
        foreach ($paths as $key => $path) {
            $this->reads[] = $path;
            $answers[$key] = $this->answer ?? Result::successWithString(self::MKVPROPEDIT);
        }

        return $answers;
    }

    /** `pe-of-ff` as MediaInfo read it, muxed by `$muxer`, with the figure the read stored before the writer was known. */
    private function file(int $id, string $muxer, bool $onDisk = true): void
    {
        $path = $this->path($id);
        if ($onDisk) {
            file_put_contents($path, str_repeat('x', 100));
            touch($path, 1_700_000_000);
        }
        $copied = !str_starts_with($muxer, 'mkvmerge');
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '{$path}', '{$id}.mkv', 'mkv', 100, 1700000000, '2026-12-17 00:00:00')");
        // A read stamps the file as waiting for its writer when another program than mkvmerge wrote it.
        $waits = $copied ? 1 : 0;
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, encoded_application, overall_bit_rate, derivation_version, waits_for_read, created_at, updated_at) VALUES ({$id}, 1700000000, 100, 'Matroska', '{$muxer}', 2117488, 1, {$waits}, '2026-12-17 00:00:00', '2026-12-17 00:00:00')");
        $figure = $copied ? "2117488, 'file_copied'" : '3071294, NULL';
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format, bit_rate, stream_size, width, height, bit_rate_figure, bit_rate_figure_source) VALUES ({$id}, 'AVC', " . ($copied ? 1_985_571 : 3_071_294) . ", 14906431, 1920, 1080, {$figure})");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, format, bit_rate, stream_size) VALUES ({$id}, 'AAC', 129170, 969975)");
    }

    private function path(int $id): string
    {
        return str_replace('\\', '/', $this->folder) . '/' . $id . '.mkv';
    }

    /** @return array{?string, ?int, ?string} the writer, the figure, and its source the file's video track stores */
    private function stored(int $id): array
    {
        $row = $this->db->querySingle('SELECT statistics_writer, bit_rate_figure, bit_rate_figure_source FROM mediainfo_video_tracks WHERE media_file_id = ' . $id, true);
        self::assertIsArray($row);

        return [$row['statistics_writer'] === null ? null : RowCast::string($row['statistics_writer']), RowCast::nullableInt($row['bit_rate_figure']), RowCast::nullableString($row['bit_rate_figure_source'])];
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ': ' . $this->db->lastErrorMsg());
    }
}
