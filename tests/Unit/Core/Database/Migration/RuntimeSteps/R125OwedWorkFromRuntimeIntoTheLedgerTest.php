<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\RuntimeSteps\R125OwedWorkFromRuntimeIntoTheLedger;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\ProcessIdentity;
use App\Library\Identity\OwedHandover;
use App\Library\Identity\OwedHandoverRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\SidecarMove;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsk;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R125OwedWorkFromRuntimeIntoTheLedger.php
 *
 * An update loses no owed work: each row of the five runtime tables becomes a row of the main
 * database's ledger, the code that works the debt reads it there as it read the table, and the
 * runtime tables go with their indexes and their count.
 */
final class R125OwedWorkFromRuntimeIntoTheLedgerTest extends TestCase
{
    use AssertsResults;

    /** The five runtime tables the step empties, as the runtime steps before it made them. */
    private const array TABLES = ['scan_owed_handovers', 'mediamanager_owed_reads', 'mediaserver_owed_reads', 'media_file_owed_sidecar_moves', 'media_file_owed_speech_profiles'];

    private SqliteConnection $db;
    private MainDatabase $main;
    private LoggerInterface $logger;
    private SqliteRunnerFactory $factory;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;
        $this->logger = self::createStub(LoggerInterface::class);
        $this->factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->db);
        $old = [
            ...RuntimeSchema::scanOwedHandoverStatements(),
            ...RuntimeSchema::mediaManagerOwedReadStatements(),
            ...RuntimeSchema::owedSidecarMoveStatements(),
            ...RuntimeSchema::owedSpeechProfileStatements(),
            'CREATE TABLE "runtime"."mediaserver_owed_reads" (
                connection_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, title_path TEXT NOT NULL, owed_at TEXT NOT NULL,
                reads INTEGER NOT NULL DEFAULT 0, next_read_at TEXT NOT NULL, rescan_asked_at TEXT,
                app_change INTEGER NOT NULL DEFAULT 0 CHECK (app_change IN (0, 1)), remote_library_id TEXT, library_mark TEXT,
                scan_mark TEXT, first_fill INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (connection_id, media_file_id)
            ) WITHOUT ROWID',
            'CREATE INDEX runtime.idx_mediaserver_owed_reads_next ON mediaserver_owed_reads(next_read_at)',
            ...TableChangeCounts::statements(['mediamanager_owed_reads' => ['columns' => ['title_path', 'reads'], 'inserts' => true, 'changed' => true]], 'runtime'),
        ];
        foreach ($old as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
        foreach ([
            "INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
                (70, '/m/TV/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 100, 1700000000, 'now'),
                (71, '/m/TV/Show/S01E02.mkv', 'S01E02.mkv', 'mkv', 200, 1700000001, 'now')",
            "INSERT INTO media_titles (id, title_path, title, created_at, updated_at) VALUES (9, '/m/TV/Show (2020)', 'Show', 'now', 'now'), (10, '/m/TV/Show', 'Show', 'now', 'now')",
            "INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (5, 9, 1, 'media', 'now', 'now'), (6, 10, 1, 'media', 'now', 'now')",
            "INSERT INTO runtime.scan_owed_handovers VALUES (5, 6, '2026-12-10 08:00:00', 3)",
            "INSERT INTO runtime.mediamanager_owed_reads VALUES ('/m/Music/Album', '2026-12-10 09:00:00', 2, '2026-12-10 09:30:00', '2026-12-10 11:00:00', NULL, NULL)",
            "INSERT INTO runtime.mediaserver_owed_reads VALUES
                (4, 70, '/m/TV/Show', '2026-12-10 10:00:00', 1, '2026-12-10 10:05:00', NULL, 1, NULL, NULL, NULL, 0),
                (4, 71, '/m/TV/Show', '2026-12-10 10:00:00', 0, '2026-12-10 10:00:00', '2026-12-10 10:01:00', 0, 'lib-1', 'mark-1', 'scan-1', 1)",
            "INSERT INTO runtime.media_file_owed_sidecar_moves VALUES (41, '/m/TV/Show/old.mkv', '/m/TV/Show/new.mkv', '[{\"old_path\":\"/m/TV/Show/old.en.srt\",\"new_path\":\"/m/TV/Show/new.en.srt\",\"folder\":false}]', 321, 'start-mark', 1765353600, 0)",
            "INSERT INTO runtime.media_file_owed_speech_profiles VALUES (70, 'en', 1, '2026-12-10 12:00:00', NULL, NULL), (71, NULL, NULL, '2026-12-10 12:01:00', 'only_dubs', '2026-12-10 12:02:00')",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The step's comment is what a reader of the ledger's rows goes by, so it names each reason the step writes. */
    public function testTheCommentNamesTheReasonsTheStepWrites(): void
    {
        $step = new \ReflectionClass(R125OwedWorkFromRuntimeIntoTheLedger::class);
        $moves = $step->getConstant('MOVES');
        self::assertIsArray($moves);
        $written = [];
        foreach ($moves as $sql) {
            self::assertIsString($sql);
            self::assertSame(1, preg_match("/SELECT '([a-z-]+)'/", $sql, $reason));
            $written[] = $reason[1];
        }
        preg_match_all('/`([a-z]+(?:-[a-z]+)+)`/', (string) $step->getDocComment(), $named);

        self::assertEqualsCanonicalizing($written, array_values(array_unique($named[1])));
    }

    public function testEveryOwedRowMovesIntoTheLedgerAndTheTablesGo(): void
    {
        $this->apply();

        self::assertSame([
            ['media-manager-read', '', 0, '/m/Music/Album', '{"read_at":"2026-12-10 09:30:00","rescan_asked_at":null,"rescanned_at":null}', 2, '2026-12-10 11:00:00', '2026-12-10 09:00:00'],
            ['media-server-read', '4', 70, '/m/TV/Show', '{"rescan_asked_at":null,"app_change":1,"remote_library_id":null,"library_mark":null,"scan_mark":null,"first_fill":0}', 1, '2026-12-10 10:05:00', '2026-12-10 10:00:00'],
            ['media-server-read', '4', 71, '/m/TV/Show', '{"rescan_asked_at":"2026-12-10 10:01:00","app_change":0,"remote_library_id":"lib-1","library_mark":"mark-1","scan_mark":"scan-1","first_fill":1}', 0, '2026-12-10 10:00:00', '2026-12-10 10:00:00'],
            ['sidecar-move', '', 41, '/m/TV/Show/old.mkv', '{"new_video_path":"/m/TV/Show/new.mkv","moves":"[{\"old_path\":\"/m/TV/Show/old.en.srt\",\"new_path\":\"/m/TV/Show/new.en.srt\",\"folder\":false}]","worker_pid":321,"worker_start_mark":"start-mark","written_at":1765353600,"unfinished_since":0}', 0, null, '2025-12-10 08:00:00'],
            ['speech-profile', '', 70, '', '{"subtitle_language":"en","audio_stream":1}', 0, null, '2026-12-10 12:00:00'],
            ['speech-profile', '', 71, '', '{"subtitle_language":null,"audio_stream":null,"refused_kind":"only_dubs","refused_at":"2026-12-10 12:02:00"}', 1, null, '2026-12-10 12:01:00'],
            ['title-handover', '2026-12-10 08:00:00', 9, '6', '3', 0, null, '2026-12-10 08:00:00'],
        ], $this->rows('SELECT reason, source, subject_id, subject_path, detail, attempts, due_at, written_at FROM scan_owed_work_items ORDER BY reason, subject_id'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(DISTINCT written_seq) FROM scan_owed_work_items'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE tbl_name IN ('" . implode("', '", self::TABLES) . "')"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.app_table_changes WHERE name = 'mediamanager_owed_reads'"));
    }

    /** Each piece of owed work reads back through the code that works it as the runtime table said it. */
    public function testTheCodeThatWorksEachDebtReadsItFromTheLedger(): void
    {
        $this->apply();
        $ledger = new OwedWorkLedger($this->main, $this->logger, $this->factory);

        self::assertEquals([new OwedHandover(9, 6, '2026-12-10 08:00:00', 3)], self::assertSucceeded((new OwedHandoverRepository($this->main, $this->logger, $this->factory, $ledger))->all()));
        self::assertSame(['/m/Music/Album'], self::assertSucceeded((new MediaManagerOwedReadRepository($this->main, $this->logger, $this->factory, $ledger))->due('2026-12-10 11:00:00')));
        $server = new MediaServerOwedReadRepository($this->main, $this->factory, $this->logger, $ledger);
        self::assertSame(
            [['connection_id' => 4, 'media_file_id' => 70, 'title_path' => '/m/TV/Show', 'reads' => 1, 'app_change' => true, 'owed_at' => '2026-12-10 10:00:00']],
            self::assertSucceeded($server->due('2026-12-10 10:05:00')),
        );
        $waits = self::assertSucceeded($server->libraryWaits());
        self::assertCount(1, $waits);
        self::assertSame(['lib-1', 'mark-1', 'scan-1', true, 71], [$waits[0]['remote_library_id'], $waits[0]['library_mark'], $waits[0]['scan_mark'], $waits[0]['first_fill'], $waits[0]['media_file_id']]);
        self::assertEquals(
            [new OwedSidecarMoves(41, '/m/TV/Show/old.mkv', '/m/TV/Show/new.mkv', [new SidecarMove('/m/TV/Show/old.en.srt', '/m/TV/Show/new.en.srt')], new ProcessIdentity(321, 'start-mark'), 1765353600)],
            self::assertSucceeded((new OwedSidecarMoveRepository($this->main, $this->logger, $this->factory, $ledger, new \App\Library\Rename\OwedRenameRows($this->main, $this->logger, $this->factory, new \App\Core\Process\RuntimeProcessContext(), new \App\Core\Files\VolumeIdentity())))->all()),
        );
        $asks = new SpeechProfileAsks($this->main, $this->logger, $this->factory, $ledger);
        self::assertEquals(new SpeechProfileAsk(70, 'en', 1, '2026-12-10 12:00:00', '/m/TV/Show/S01E01.mkv', 100, 1700000000), self::assertSucceeded($asks->next()));
        self::assertSame(SpeechProfileRefusal::from('only_dubs'), self::assertSucceeded($asks->refusalOf(71)));
    }

    /** A sidecar row written after the update takes a number no moved row holds. */
    public function testANewSidecarRowTakesAnIdPastEveryMovedOne(): void
    {
        $this->apply();
        $ledger = new OwedWorkLedger($this->main, $this->logger, $this->factory);

        $id = self::assertSucceeded((new OwedSidecarMoveRepository($this->main, $this->logger, $this->factory, $ledger, new \App\Library\Rename\OwedRenameRows($this->main, $this->logger, $this->factory, new \App\Core\Process\RuntimeProcessContext(), new \App\Core\Files\VolumeIdentity())))->write('/m/a.mkv', '/m/b.mkv', [], new ProcessIdentity(1, 'mark'), 1765353600));

        self::assertGreaterThan(41, $id);
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->apply();
        $before = $this->rows('SELECT * FROM scan_owed_work_items ORDER BY id');

        $this->apply();

        self::assertSame($before, $this->rows('SELECT * FROM scan_owed_work_items ORDER BY id'));
    }

    private function apply(): void
    {
        $step = new R125OwedWorkFromRuntimeIntoTheLedger();
        self::assertSame(125, $step->targetVersion());
        $result = $step->apply($this->db, new RuntimeDdlOperations(), $this->logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $rows[] = $row;
        }

        return $rows;
    }
}
