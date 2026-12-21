<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedOutputReturner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * A rejected output returns whole to Staged Files with its snapshot and copies gone, or stays in
 * the trash with a reason. It never touches the live file.
 */
final class StagedOutputReturnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TASK = 'splitkey';

    private SqliteConnection $db;
    private string $base;
    private string $trashDir;
    private string $source;
    private StagedOutputRepository $staged;

    protected function setUp(): void
    {
        $this->base = PathNormalizer::normalize($this->createTemporaryDirectory('staged-return'));
        $this->trashDir = $this->base . '/trash';
        mkdir($this->trashDir . '/Rejected', 0777, true);
        mkdir($this->base . '/lib/.tmp', 0777, true);
        $this->source = $this->base . '/lib/Show.mkv';
        file_put_contents($this->source, 'original');

        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL);
            CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT);
            CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE media_file_trash_entries (media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE jobs (id INTEGER PRIMARY KEY);
            CREATE TABLE task_processed_files (task_key TEXT, media_file_id INTEGER, status TEXT, job_id INTEGER, updated_at TEXT, PRIMARY KEY (task_key, media_file_id));
            INSERT INTO jobs VALUES (12);
            SQL);
        $this->db->exec(CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(CurrentSchema::stagedOutputRejectionsDdl());
        $this->db->exec(V83StagedOutputs::ddl());
        $this->db->exec('ALTER TABLE staged_outputs ADD COLUMN review_reason TEXT');
        $this->db->exec('ALTER TABLE staged_outputs RENAME COLUMN task_id TO task_key');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->staged = new StagedOutputRepository($main, new SqliteRunnerFactory(), $logger, new TaskRegistry(), new ResultHandler($logger));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testBothFilesReturnAndTheRecordsGo(): void
    {
        $copies = $this->rejected(['S01E01.mkv', 'S01E02.mkv']);
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects(self::once())->method('updateJobFileStatus')
            ->with(12, 40, 'evaluated', null, JobFileEffect::Staged, self::anything())
            ->willReturn(Result::successWithInt(1));
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects(self::once())->method('changed');
        // The staging run's row turns staged again and loses its Allow Again, so its open monitor
        // hears, though the row no longer reads rejected by the time the lift is told.
        $notifier->expects(self::once())->method('rejectionLifted')->with(self::TASK, 40, [12]);
        $this->db->exec("INSERT INTO task_processed_files VALUES ('" . self::TASK . "', 40, 'rejected', 12, '2026-11-01')");

        $result = $this->returner(lifecycle: $lifecycle, notifier: $notifier)->returnToStaged($copies[1]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->source, $result->getValue());

        $row = $this->staged->listWaiting()->getValue()[0];
        self::assertInstanceOf(StagedOutput::class, $row);
        self::assertSame([$this->base . '/lib/.tmp/S01E01.mkv', $this->base . '/lib/.tmp/S01E02.mkv'], array_map(static fn(StagedFile $file): string => $file->tempPath, $row->files));
        self::assertSame('content S01E02.mkv', file_get_contents($this->base . '/lib/.tmp/S01E02.mkv'));
        self::assertSame('original', file_get_contents($this->source));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM staged_output_rejections'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files'), 'A skip on later runs is lifted.');
        self::assertDirectoryDoesNotExist($this->trashDir . '/Rejected');
    }

    public function testAnotherOutputWaitingRefuses(): void
    {
        $copies = $this->rejected(['S01E01.mkv']);
        self::assertTrue($this->staged->stage(12, self::TASK, 40, $this->source, 8, (int) filemtime($this->source), [], null, 1)->isSuccess());

        self::assertSame(
            NameMark::fromStars('Another output of this file waits in *Staged Files*. Accept or reject it first.'),
            $this->returner()->refusal($copies[0]),
        );
    }

    /** A scan that read the original again gives it a new row, and the path still names it. */
    public function testAnOutputWaitingForTheSamePathUnderANewRowRefuses(): void
    {
        $copies = $this->rejected(['S01E01.mkv']);
        self::assertTrue($this->staged->stage(12, self::TASK, 41, $this->source, 8, (int) filemtime($this->source), [], null, 1)->isSuccess());

        self::assertSame(
            NameMark::fromStars('Another output of this file waits in *Staged Files*. Accept or reject it first.'),
            $this->returner()->refusal($copies[0]),
        );
    }

    public function testAChangedOriginalRefuses(): void
    {
        $copies = $this->rejected(['S01E01.mkv']);
        file_put_contents($this->source, 'a longer replacement');

        self::assertSame(
            'The original file changed after this output was made, so the output belongs to a version that is gone.',
            $this->returner()->refusal($copies[0]),
        );
    }

    public function testAFileGoneFromTheTrashRefusesWholeOutput(): void
    {
        $copies = $this->rejected(['S01E01.mkv', 'S01E02.mkv']);
        unlink($copies[1]->trashPath);

        self::assertSame(
            'S01E02.mkv is no longer in the trash, and an output cannot return in part.',
            $this->returner()->refusal($copies[0]),
        );

        $result = $this->returner()->returnToStaged($copies[0]);
        self::assertTrue($result->isFailure());
        self::assertFileExists($copies[0]->trashPath);
    }

    public function testLibraryAccessRefuses(): void
    {
        $copies = $this->rejected(['S01E01.mkv']);

        self::assertStringStartsWith(
            'This output cannot return:',
            $this->returner(policy: FixedWritePolicy::readOnlyUnder([$this->base . '/lib']))->refusal($copies[0]),
        );
    }

    public function testACopyWithNoSnapshotRefuses(): void
    {
        $copies = $this->rejected(['S01E01.mkv']);
        $this->db->exec('DELETE FROM staged_output_rejections');

        self::assertSame(
            NameMark::fromStars('This rejected output kept no review record, so it cannot return to *Staged Files*.'),
            $this->returner()->refusal($copies[0]),
        );
    }

    public function testAFailedMovePutsTheEarlierFileBack(): void
    {
        $copies = $this->rejected(['S01E01.mkv', 'S01E02.mkv']);

        $result = $this->returner(transfer: FileTransferFactory::crossDeviceRefusingCopyFrom([$copies[1]->trashPath]))->returnToStaged($copies[0]);

        self::assertTrue($result->isFailure());
        self::assertSame('content S01E01.mkv', file_get_contents($copies[0]->trashPath));
        self::assertFileDoesNotExist($this->base . '/lib/.tmp/S01E01.mkv');
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM staged_output_rejections'));
    }

    /**
     * Writes what a rejection leaves: the snapshot, a copy row per file and the files.
     *
     * @param list<string> $names
     * @return list<TrashCopy>
     */
    private function rejected(array $names): array
    {
        $files = [];
        $copies = [];
        foreach ($names as $name) {
            $files[] = new StagedFile($this->base . '/lib/.tmp/old-' . $name, $this->base . '/lib/' . $name, StagedFileRole::Part, OutputKind::AddIndependent);
            $path = $this->trashDir . '/Rejected/' . $name . '.trashed';
            file_put_contents($path, 'content ' . $name);
            $copies[] = $this->insertCopy($path, $this->base . '/lib/' . $name);
        }
        clearstatcache();
        self::assertTrue($this->staged->keepRejectedOutput(new StagedOutput(
            id: 0,
            jobId: 12,
            taskKey: self::TASK,
            mediaFileId: 40,
            sourcePath: $this->source,
            sourceSize: 8,
            sourceMtime: (int) filemtime($this->source),
            files: $files,
            bytes: 7,
            stagedAt: '2026-11-01 10:00:00',
        ))->isSuccess());

        return $copies;
    }

    private function insertCopy(string $path, string $finalPath): TrashCopy
    {
        $stmt = $this->db->prepare(
            "INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, original_path, created_at)
             VALUES (40, :source, 12, :task, 'rejected', :path, :final, '2026-11-01 10:00:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':source', $this->source, SQLITE3_TEXT);
        $stmt->bindValue(':task', self::TASK, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':final', $finalPath, SQLITE3_TEXT);
        $stmt->execute();

        return new TrashCopy($this->db->lastInsertRowID(), 40, $this->source, null, 12, self::TASK, TrashCopyRole::REJECTED, $path, $finalPath, null, null, null, '2026-11-01 10:00:00');
    }

    private function returner(
        ?WritePolicy $policy = null,
        ?FileTransfer $transfer = null,
        ?TaskJobLifecycleRepository $lifecycle = null,
        ?StagedOutputNotifier $notifier = null,
    ): StagedOutputReturner {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $locations = TrashLocationsFactory::forConfig($config);
        $temps = new class ($this->base) extends OutputTempPathProvider {
            /** @noinspection PhpMissingParentConstructorInspection Only the path is used. */
            public function __construct(private readonly string $base) {}

            #[\Override]
            public function forDestination(string $destination, string $sourcePath): Result
            {
                return Result::successWithString($this->base . '/lib/.tmp/' . basename($destination));
            }

            #[\Override]
            public function release(string $path): void {}
        };
        if ($lifecycle === null) {
            $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
            $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));
        }

        return new StagedOutputReturner(
            $this->staged,
            new TrashCopyRepository($main, new SqliteRunnerFactory(), $locations, $logger),
            $locations,
            $transfer ?? FileTransferFactory::sameDevice(),
            $temps,
            $policy ?? FixedWritePolicy::readAndWrite(),
            new DirectoryTools($logger),
            $lifecycle,
            $notifier ?? self::createStub(StagedOutputNotifier::class),
            new ResultHandler($logger),
            $logger,
        );
    }
}
