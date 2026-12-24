<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\EndedOutputTemps;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\FileTransferFactory;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A canceled run, or one whose worker a signal ended, left its unfinished output, as large as the
 * file it was to replace, in the hidden `.tmp` folder beside that file: 4,371,387,373 bytes after a
 * cancel of Fix IsStreamable on guest 1210. Tabularr now removes the outputs the ledger recorded for
 * a process that has ended, and nothing else in that folder.
 */
final class EndedOutputTempsTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /** Above every Linux pid_max, so no process has it. */
    private const int DEAD_PID = NoSuchProcess::PID;

    private string $root;
    private SqliteConnection $db;
    private TempFileRegistry $registry;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('ended-output-temps');
        $logger = self::createStub(LoggerInterface::class);
        $this->db = (new SqliteConnectionFactory())->open($this->root . '/main.db', $logger);
        self::assertSucceeded((new RuntimeDatabase($logger, $this->root))->ensureAttached($this->db));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->registry = new TempFileRegistry($main, new SqliteRunnerFactory(), new RuntimeProcessContext(), $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    public function testTheEndedWorkersOutputGoesAndAFileTabularrDidNotMakeStays(): void
    {
        $tmp = $this->root . '/Show/Season 01/.tmp';
        mkdir($tmp, 0777, true);
        $output = $this->file($tmp . '/Show - S01E01.3fa9c2d1.mp4');
        $this->record($output, self::DEAD_PID);
        // A person's files in a folder of the same name, one named the way Tabularr names its own.
        $foreign = $this->file($tmp . '/notes.txt');
        $lookalike = $this->file($tmp . '/Show - S01E02.7be41a0c.mp4');

        self::assertSame(1, $this->ended()->removeOutputsOf(self::DEAD_PID)->count());

        self::assertFileDoesNotExist($output);
        self::assertSame([], self::assertSucceeded($this->registry->recordedBy(self::DEAD_PID)));
        self::assertFileExists($foreign);
        self::assertFileExists($lookalike);
    }

    /**
     * The output of a move into a share that stopped answering is on that share, so it is asked about
     * only through the guard, from a child, and keeps its row for the next time rather than hold the
     * background runner that ends the run until the share answers.
     */
    public function testAnOutputOnASilentShareKeepsItsRowAndIsAskedOnlyThroughTheGuard(): void
    {
        $share = '//nas882/media';
        $output = $share . '/Show/Season 01/.tmp/Show - S01E01.3fa9c2d1.mkv';
        $this->record($output, self::DEAD_PID);
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();

        self::assertSame(0, $this->ended(guard: \Tests\Support\Files\ProbeGuardFactory::silentShare($share, $disk))->removeOutputsOf(self::DEAD_PID)->count());

        self::assertSame([$output => self::DEAD_PID], self::assertSucceeded($this->registry->recordedBy(self::DEAD_PID)), 'The row stays for the next time.');
        self::assertContains($share, $disk->asked);
    }

    public function testTheFolderGoesWithTheLastOutput(): void
    {
        $tmp = $this->root . '/Movie (2020)/.tmp';
        mkdir($tmp, 0777, true);
        $output = $this->file($tmp . '/Movie (2020).a1b2c3d4.mkv');
        $this->record($output, self::DEAD_PID);

        self::assertSame(1, $this->ended()->removeOutputsOf(self::DEAD_PID)->count());

        self::assertDirectoryDoesNotExist($tmp);
        self::assertDirectoryExists($this->root . '/Movie (2020)');
    }

    /**
     * A stopped OCR run left its folder of cue pictures, 100 pictures and 14 MB on guest 1499, until
     * Clean Up Tabularr Data. The folder is recorded while Tesseract reads, so the stop deletes it
     * with its pictures at once, while a recorded folder of any other name keeps what it holds.
     */
    public function testAStoppedReadsFolderOfCuePicturesGoesWithItsPictures(): void
    {
        $folder = $this->root . '/scratch-4f2a0b1c2d3e/ocr-0a1b2c3d4e5f';
        mkdir($folder, 0777, true);
        $this->file($folder . '/000.pgm');
        $this->file($folder . '/001.pgm');
        $this->file($folder . '/cues.txt');
        $this->record($folder, self::DEAD_PID);
        $other = $this->root . '/scratch-4f2a0b1c2d3e/notes';
        mkdir($other);
        $kept = $this->file($other . '/a.txt');
        $this->record($other, self::DEAD_PID);

        $removed = $this->ended()->removeOutputsOf(self::DEAD_PID);
        self::assertSame([0, 1], [$removed->files, $removed->pictureFolders]);

        self::assertDirectoryDoesNotExist($folder);
        self::assertFileExists($kept);
        self::assertSame([$other => self::DEAD_PID], self::assertSucceeded($this->registry->recordedBy(self::DEAD_PID)));
    }

    /** Another process's output is that process's work, and a live process's work stays. */
    public function testOnlyTheNamedProcessesOutputsGoAndALiveProcessKeepsItsOwn(): void
    {
        $tmp = $this->root . '/.tmp';
        mkdir($tmp, 0777, true);
        $mine = $this->file($tmp . '/a.1a2b3c4d.mkv');
        $other = $this->file($tmp . '/b.5e6f7a8b.mkv');
        $live = $this->file($tmp . '/c.9c0d1e2f.mkv');
        $this->record($mine, self::DEAD_PID);
        $this->record($other, self::DEAD_PID - 1);
        $this->record($live, (int) getmypid());

        self::assertSame(1, $this->ended()->removeOutputsOf(self::DEAD_PID)->count());
        self::assertSame(0, $this->ended()->removeOutputsOf((int) getmypid())->count());

        self::assertFileDoesNotExist($mine);
        self::assertFileExists($other);
        self::assertFileExists($live);
    }

    /**
     * The background runner's start removes the outputs of every ended process at once, rather
     * than a day later, and leaves the outputs of a live process and of a row that names none.
     */
    public function testTheRunnersStartRemovesEveryEndedProcesssOutputsWhateverTheirAge(): void
    {
        $tmp = $this->root . '/.tmp';
        mkdir($tmp, 0777, true);
        $justNow = $this->file($tmp . '/a.1a2b3c4d.mkv');
        $other = $this->file($tmp . '/b.5e6f7a8b.mkv');
        $live = $this->file($tmp . '/c.9c0d1e2f.mkv');
        $nobody = $this->file($tmp . '/d.3a4b5c6d.mkv');
        $this->record($justNow, self::DEAD_PID);
        $this->record($other, self::DEAD_PID - 1);
        $this->record($live, (int) getmypid());
        $this->record($nobody, 0);

        self::assertSame(2, $this->ended()->removeOutputsOfEndedProcesses());

        self::assertFileDoesNotExist($justNow);
        self::assertFileDoesNotExist($other);
        self::assertFileExists($live);
        self::assertFileExists($nobody);
    }

    /** A staged output waits for a person, and a library set to read only keeps its files. */
    public function testAStagedOutputAndAReadOnlyLibraryKeepTheirFiles(): void
    {
        $tmp = $this->root . '/.tmp';
        mkdir($tmp, 0777, true);
        $staged = $this->file($tmp . '/a.1a2b3c4d.mkv');
        $this->record($staged, self::DEAD_PID);
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::successWithArray([PathNormalizer::onDiskKey($staged) => true]));

        self::assertSame(0, $this->ended($held)->removeOutputsOf(self::DEAD_PID)->count());
        self::assertFileExists($staged);

        $refused = WriteVerdict::refused(WriteRefusal::LibraryReadOnly, 'This library is read only.');
        self::assertSame(0, $this->ended(null, $refused)->removeOutputsOf(self::DEAD_PID)->count());
        self::assertFileExists($staged);
        self::assertCount(1, self::assertSucceeded($this->registry->recordedBy(self::DEAD_PID)));
    }

    /** A list of staged outputs that cannot be read removes nothing, because a staged output lost to it is a person's work. */
    public function testAnUnreadableStagedListRemovesNothing(): void
    {
        $tmp = $this->root . '/.tmp';
        mkdir($tmp, 0777, true);
        $output = $this->file($tmp . '/a.1a2b3c4d.mkv');
        $this->record($output, self::DEAD_PID);
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::databaseFailure('database is locked'));

        self::assertSame(0, $this->ended($held)->removeOutputsOf(self::DEAD_PID)->count());
        self::assertFileExists($output);
    }

    private function ended(?HeldOutputTemps $held = null, ?WriteVerdict $verdict = null, ?\App\Core\Files\UnreachableRootGuard $guard = null): EndedOutputTemps
    {
        if ($held === null) {
            $held = self::createStub(HeldOutputTemps::class);
            $held->method('heldPathKeys')->willReturn(Result::successWithArray([]));
        }
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn($verdict ?? WriteVerdict::allowed());
        $logger = self::createStub(LoggerInterface::class);

        return new EndedOutputTemps($this->registry, $held, $policy, FileTransferFactory::crossDevice(), new ResultHandler($logger), $logger, $guard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything());
    }

    private function file(string $path): string
    {
        self::assertNotFalse(file_put_contents($path, 'partial output'));

        return $path;
    }

    /** Records `$path` as handed to `$pid`, as the worker's own registry does before it writes. */
    private function record(string $path, int $pid): void
    {
        $statement = $this->db->prepare('INSERT INTO runtime.temp_files VALUES (:path, :source, :token, :pid, :created)');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':source', dirname($path, 2) . '/source.mkv', SQLITE3_TEXT);
        $statement->bindValue(':token', (string) $pid, SQLITE3_TEXT);
        $statement->bindValue(':pid', $pid, SQLITE3_INTEGER);
        $statement->bindValue(':created', DbClock::now(), SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
    }
}
