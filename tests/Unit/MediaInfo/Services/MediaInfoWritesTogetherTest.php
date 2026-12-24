<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\InProcessPathAnswerProbe;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\MediaInfoWriteBatch;
use App\MediaInfo\Services\StatisticsWriterReader;
use App\MediaInfo\Services\StatisticsWriterRun;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\FixedHeldFileProbe;
use Tests\Support\MediaInfo\MediaInfoReadPoolFactory;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * Proves that a parallel populate writes what its reads found about fifty files to a transaction,
 * against a real database and a read pool that runs a stand-in mediainfo.
 *
 * Beside the media server steps of a Scan & Update, one transaction for each file waited for the
 * write lock 9,851 times for 10,000 files, and the reads waited with it. The count of commits is
 * the gate's check, because a timing moves with the machine's load.
 */
final class MediaInfoWritesTogetherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** What the stand-in prints for every file: a General track and a video track. */
    private const string ANSWER = '{"creatingLibrary":{"name":"MediaInfoLib","version":"24.01"},"media":{"@ref":"x","track":['
        . '{"@type":"General","VideoCount":"1","Format":"Matroska","Duration":"1.000"},'
        . '{"@type":"Video","Format":"AVC","Width":"320","Height":"240"}]}}';

    private string $tempDir;
    private MainDatabase $mainDatabase;
    private SqliteConnection $db;
    private MediaInfoRepository $repository;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('mediainfo-writes-together');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $this->mainDatabase->getDb();
        $this->migrate();

        $logger = self::createStub(LoggerInterface::class);
        $exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $exclusions->method('current')->willReturn(ScanExclusionPolicy::none());
        $this->repository = new MediaInfoRepository($this->mainDatabase, $logger, new ResultHandler($logger), new SqliteRunnerFactory(), $exclusions);
    }

    /**
     * The 120 files of a run whose clock stands still are written in three transactions, 50, 50,
     * and the last 20 at the run's end, rather than in one for each file.
     */
    public function testTheReadsOfAParallelRunAreWrittenFiftyFilesToATransaction(): void
    {
        $ids = $this->seedFiles(120);

        [$stats, $runs] = $this->db->countingStatements(
            fn(): array => $this->service(new SettableMonotonicClock())->populateForMediaFileIds($ids),
        );

        self::assertSame(['processed' => 120, 'skipped' => 0, 'refreshed' => 120, 'failed' => 0, 'gone' => 0], $stats);
        self::assertSame(120, $this->storedFiles());
        self::assertSame(
            (int) ceil(120 / SettingsRegistry::MEDIAINFO_WRITE_BATCH_FILES),
            $runs['COMMIT'] ?? 0,
            'The reads are written in batches of ' . SettingsRegistry::MEDIAINFO_WRITE_BATCH_FILES . ' files.',
        );
    }

    /**
     * A file is written within a second of its read when fewer than fifty follow it, so a slow run
     * still shows each file soon. The clock moves a second at each file the run counts.
     */
    public function testAReadWaitsNoLongerThanASecondForItsWrite(): void
    {
        $ids = $this->seedFiles(6);
        $clock = new SettableMonotonicClock();
        $hook = static function (int $mediaFileId, string $stage) use ($clock): void {
            if ($stage === 'before') {
                $clock->advance(SettingsRegistry::MEDIAINFO_WRITE_BATCH_SECONDS);
            }
        };

        [, $runs] = $this->db->countingStatements(
            fn(): array => $this->service($clock)->populateForMediaFileIds($ids, $hook),
        );

        self::assertSame(6, $this->storedFiles());
        self::assertGreaterThanOrEqual(3, $runs['COMMIT'] ?? 0, 'A held read is written once it has waited a second.');
    }

    /**
     * The hook hears that a file was read only once its row is committed, because a caller that
     * hears it reads the file's row, as a scan does for the tags of a song. A second connection
     * sees only what was committed.
     */
    public function testTheHookHearsOfAReadOnlyOnceItsRowIsCommitted(): void
    {
        $ids = $this->seedFiles(70);
        $reader = new \PDO('sqlite:' . $this->tempDir . '/tabularr.db');
        $missing = [];
        $hook = static function (int $mediaFileId, string $stage) use ($reader, &$missing): void {
            if ($stage !== 'after') {
                return;
            }
            $found = $reader->query('SELECT COUNT(*) FROM mediainfo_general_tracks WHERE media_file_id = ' . $mediaFileId);
            if ($found === false || (int) $found->fetchColumn() !== 1) {
                $missing[] = $mediaFileId;
            }
        };

        $stats = $this->service(new SettableMonotonicClock())->populateForMediaFileIds($ids, $hook);

        self::assertSame(70, $stats['refreshed']);
        self::assertSame([], $missing, 'Every file the hook heard of has its row committed.');
    }

    /**
     * A record the database refuses leaves its file without a row and counts it as failed, and
     * the other records of its transaction are stored.
     */
    public function testARefusedRecordFailsItsFileAndTheOthersAreStored(): void
    {
        $ids = $this->seedFiles(10);
        $refused = $ids[3];
        $this->db->exec('CREATE TRIGGER refuse_one BEFORE INSERT ON mediainfo_general_tracks WHEN NEW.media_file_id = '
            . $refused . " BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $stages = [];
        $hook = static function (int $mediaFileId, string $stage) use (&$stages): void {
            if ($stage !== 'before') {
                $stages[$mediaFileId] = $stage;
            }
        };

        $stats = $this->service(new SettableMonotonicClock())->populateForMediaFileIds($ids, $hook);

        self::assertSame(['processed' => 10, 'skipped' => 0, 'refreshed' => 9, 'failed' => 1, 'gone' => 0], $stats);
        self::assertSame(9, $this->storedFiles());
        self::assertSame('failed', $stages[$refused] ?? null);
    }

    /**
     * While another connection holds the write lock, as a media server step writing a page does,
     * the reads go on and their records are kept, and they are written once the lock is free. A
     * write that waited for the lock left the read slots empty for the whole wait, and here it
     * waits until it gives up, because the lock is released only once 110 files are read.
     */
    public function testTheReadsGoOnWhileAnotherConnectionHoldsTheWriteLock(): void
    {
        $ids = $this->seedFiles(120);
        $this->db->busyTimeout(100);
        $lane = new \PDO('sqlite:' . $this->tempDir . '/tabularr.db');
        $lane->exec('BEGIN IMMEDIATE');
        $read = 0;
        $storedWhileHeld = null;
        $hook = function (int $mediaFileId, string $stage) use ($lane, &$read, &$storedWhileHeld): void {
            if ($stage === 'before' && ++$read === 110) {
                $storedWhileHeld = $this->storedFiles();
                $lane->exec('COMMIT');
            }
        };

        $stats = $this->service(new SettableMonotonicClock())->populateForMediaFileIds($ids, $hook);

        self::assertSame(0, $storedWhileHeld, 'Nothing is written while the lock is held.');
        self::assertSame(['processed' => 120, 'skipped' => 0, 'refreshed' => 120, 'failed' => 0, 'gone' => 0], $stats);
        self::assertSame(120, $this->storedFiles());
    }

    /**
     * Past the ceiling of records held, and at the end of a run, a write waits for the lock as
     * every write does, so a lock held for good cannot hold an unbounded number of records.
     */
    public function testAWriteWaitsForTheLockPastTheCeilingAndAtTheEnd(): void
    {
        self::assertSame(
            [true, false, false],
            [
                MediaInfoWriteBatch::mayKeep(SettingsRegistry::MEDIAINFO_WRITE_HELD_MOST_FILES - 1, false),
                MediaInfoWriteBatch::mayKeep(SettingsRegistry::MEDIAINFO_WRITE_HELD_MOST_FILES, false),
                MediaInfoWriteBatch::mayKeep(1, true),
            ],
        );
    }

    /**
     * Each transaction that stores reads tells an open New Subtitles page the IDs of the files it
     * stored, once per transaction, so a row that names its video by the file's name is drawn
     * again with the resolution MediaInfo measured.
     */
    public function testEachWriteAnnouncesTheFilesItStored(): void
    {
        $ids = $this->seedFiles(60);
        $publisher = new \Tests\Support\Realtime\RecordingMercurePublisher();

        $this->service(new SettableMonotonicClock(), $publisher)->populateForMediaFileIds($ids);

        self::assertCount(2, $publisher->mediaInfoRead, 'One announcement a transaction.');
        $announced = array_merge(...$publisher->mediaInfoRead);
        sort($announced);
        self::assertSame($ids, $announced);
    }

    /** A service with two reads at once and a stand-in mediainfo that answers at once. */
    /**
     * A parallel run reads the writers of the statistics tags of
     * its files together, as many at once as its MediaInfo reads, once their records are written,
     * rather than one after another beside the reads, and stores each with its bitrate.
     */
    public function testAParallelRunReadsTheWritersOfItsFilesTogether(): void
    {
        $ids = $this->seedFiles(5);
        $calls = [];
        $writers = self::createStub(StatisticsWriterReader::class);
        $writers->method('complete')->willReturnCallback(static function (\App\MediaInfo\Models\MediaInfoRecord $record) use (&$calls): \App\MediaInfo\Models\MediaInfoRecord {
            $calls[] = 'one';

            return $record;
        });
        $writers->method('readMany')->willReturnCallback(static function (array $paths, int $atOnce) use (&$calls): array {
            $calls[] = [count($paths), $atOnce];

            return array_map(static fn(): Result => Result::successWithString("mkvpropedit v92.0 ('Everglow') 64-bit"), $paths);
        });
        $copied = '{"creatingLibrary":{"name":"MediaInfoLib","version":"25.04"},"media":{"@ref":"x","track":['
            . '{"@type":"General","VideoCount":"1","AudioCount":"1","Format":"Matroska","Duration":"60.000","OverallBitRate":"9229977","Encoded_Application":"HandBrake 1.9.2 2025022400"},'
            . '{"@type":"Video","Format":"AVC","Width":"1920","Height":"1080","Duration":"60.000","BitRate":"5500000","StreamSize":"41250000"},'
            . '{"@type":"Audio","Format":"DTS","BitRate":"3700000","BitRate_Mode":"VBR","StreamSize":"27750000"}]}}';

        $stats = $this->service(new SettableMonotonicClock(), answer: $copied, writers: $writers)->populateForMediaFileIds($ids);

        self::assertSame(5, $stats['refreshed']);
        self::assertSame([[5, 2]], $calls, 'one read of the five files, two at once, and none alone');
        $rows = $this->db->query('SELECT statistics_writer, bit_rate_figure, bit_rate_figure_source FROM mediainfo_video_tracks ORDER BY media_file_id');
        self::assertNotFalse($rows);
        $count = 0;
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertSame(["mkvpropedit v92.0 ('Everglow') 64-bit", 5_500_000, null], [$row['statistics_writer'], $row['bit_rate_figure'], $row['bit_rate_figure_source']]);
            $count++;
        }
        self::assertSame(5, $count);
    }

    /** A scan reads MediaInfo in several calls, and once one writer read of it has hung, its later calls read none. */
    public function testTheCallsOfOneScanShareTheEndOfTheWriterReads(): void
    {
        $ids = $this->seedFiles(4);
        $run = new StatisticsWriterRun();
        $calls = [];
        $writers = self::createStub(StatisticsWriterReader::class);
        $writers->method('readMany')->willReturnCallback(function (array $paths, int $atOnce, int $seconds, ?StatisticsWriterRun $given) use (&$calls, $run): array {
            self::assertSame($run, $given);
            $calls[] = count($paths);
            $given->endAfter('/a.mkv', 45, self::createStub(LoggerInterface::class));

            return array_map(static fn(): Result => Result::commandFailure('ffprobe timed out'), $paths);
        });
        $copied = '{"creatingLibrary":{"name":"MediaInfoLib","version":"25.04"},"media":{"@ref":"x","track":['
            . '{"@type":"General","VideoCount":"1","Format":"Matroska","Duration":"60.000","OverallBitRate":"9229977","Encoded_Application":"HandBrake 1.9.2 2025022400"},'
            . '{"@type":"Video","Format":"AVC","Width":"1920","Height":"1080","Duration":"60.000","BitRate":"5500000","StreamSize":"41250000"}]}}';
        $service = $this->service(new SettableMonotonicClock(), answer: $copied, writers: $writers);

        self::assertSame(2, $service->populateForMediaFileIds(array_slice($ids, 0, 2), writerRun: $run)['refreshed']);
        self::assertSame(2, $service->populateForMediaFileIds(array_slice($ids, 2), writerRun: $run)['refreshed']);

        self::assertSame([2], $calls);
        self::assertSame(4, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_video_tracks WHERE statistics_writer IS NULL'), 'every file stays owed its read');
    }

    private function service(MonotonicClock $clock, ?\Tests\Support\Realtime\RecordingMercurePublisher $publisher = null, string $answer = self::ANSWER, ?StatisticsWriterReader $writers = null): MediaInfoService
    {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(2);
        $exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $exclusions->method('current')->willReturn(ScanExclusionPolicy::none());
        $ffprobe = self::createStub(FfprobeFallbackProber::class);
        $ffprobe->method('probe')->willReturn(Result::runtimeFailure('no ffprobe here'));
        $program = MediaInfoReadPoolFactory::php('echo ' . var_export($answer, true) . ';');

        return new MediaInfoService(
            $clock,
            $config,
            $logger,
            new ResultHandler($logger),
            $this->repository,
            new MediaInfoJsonParser($logger, new LanguageUtils(), new MusicTagNormalizer()),
            self::createStub(\App\Core\Process\CommandRunner::class),
            MediaInfoReadPoolFactory::reading($config, $logger, $program),
            ToolPaths::offPath(),
            $ffprobe,
            $exclusions,
            new PathAnswerWait(new InProcessPathAnswerProbe(), $logger),
            new FixedHeldFileProbe(),
            $publisher ?? new \Tests\Support\Realtime\RecordingMercurePublisher(),
            $writers ?? \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );
    }

    /**
     * Live files on disk with their rows, none of them with MediaInfo yet.
     *
     * @return list<int>
     */
    private function seedFiles(int $count): array
    {
        $now = '2026-12-05 10:00:00';
        $this->db->exec("INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('Seed', '"
            . \SQLite3::escapeString($this->tempDir) . "', '{$now}', '{$now}')");
        $titleId = (int) $this->db->lastInsertRowID();
        $ids = [];
        for ($index = 1; $index <= $count; $index++) {
            $path = $this->tempDir . '/file-' . $index . '.mkv';
            file_put_contents($path, str_repeat('x', $index));
            $this->db->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ({$titleId}, '{$now}', '{$now}')");
            $itemId = (int) $this->db->lastInsertRowID();
            $this->db->exec('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('
                . $itemId . ", '" . \SQLite3::escapeString($path) . "', 'file-" . $index . ".mkv', 'mkv', "
                . (int) filesize($path) . ', ' . (int) filemtime($path) . ", '{$now}')");
            $ids[] = (int) $this->db->lastInsertRowID();
        }

        return $ids;
    }

    private function storedFiles(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks');
    }

    private function migrate(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $main, self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }
}
