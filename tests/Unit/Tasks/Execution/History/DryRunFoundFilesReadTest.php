<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\History\DryRunLeftOutRows;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The files Run for Real on the files a dry run found takes, read from the dry run's own list:
 * the files it would change, failed, or put off, with every file of a season or title that holds
 * one, and never a file it found unchanged or skipped for good, less the rows a person left out.
 */
final class DryRunFoundFilesReadTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;
    use ListsSeededJobFiles;

    private SqliteConnection $db;
    private TaskFileHistoryRepository $history;
    private DryRunLeftOutRows $leftOut;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('found-files');
        $this->db = new SqliteConnection($dir . '/library.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $this->db->enableExceptions(true);
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, filename TEXT, file_extension TEXT, deleted_at TEXT)');
        self::assertSucceeded((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($this->db));

        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->history = new TaskFileHistoryRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        $this->leftOut = new DryRunLeftOutRows($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A run that reports by file takes the files it would change, failed, or put off, a moved
     * file at the path a scan recorded with the path the dry run listed beside it, and not the
     * files it left unchanged or skipped for good, nor a file a person left out until it is put back.
     */
    public function testAFileRunTakesWhatItWouldChangeOrCouldNotJudgeLessWhatWasLeftOut(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension) VALUES
            (901, '/tv/a.mkv', 'a.mkv', 'mkv'), (902, '/tv/b.mkv', 'b.mkv', 'mkv'), (903, '/tv/c.mkv', 'c.mkv', 'mkv'),
            (904, '/tv/d.mkv', 'd.mkv', 'mkv'), (905, '/tv/e.mkv', 'e.mkv', 'mkv'), (906, '/tv/f.mkv', 'f.mkv', 'mkv'),
            (907, '/tv/moved/g.mkv', 'g.mkv', 'mkv'), (908, '/tv/h.mkv', 'h.mkv', 'mkv')");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, file_path, status, effect) VALUES
            (1, 901, '/tv/a.mkv', 'evaluated', 'would_change'),
            (1, 902, '/tv/b.mkv', 'evaluated', NULL),
            (1, 903, '/tv/c.mkv', 'failed', NULL),
            (1, 904, '/tv/d.mkv', 'skipped', 'deferred'),
            (1, 905, '/tv/e.mkv', 'skipped', NULL),
            (1, 906, '/tv/f.mkv', 'evaluated', 'would_change'),
            (1, 907, '/tv/g.mkv', 'evaluated', 'would_change'),
            (2, 908, '/tv/h.mkv', 'evaluated', 'would_change')");
        $this->listSeededJobFiles($this->db);
        $seqOfF = (int) $this->db->querySingle('SELECT seq FROM runtime.job_listed_files WHERE job_id = 1 AND media_file_id = 906');

        self::assertSucceeded($this->leftOut->choose(1, $seqOfF, false, true));
        self::assertSame(['files' => [$seqOfF], 'units' => []], self::assertSucceeded($this->leftOut->of(1)));
        self::assertSame([
            ['path' => '/tv/a.mkv', 'listed_path' => '/tv/a.mkv', 'unit_id' => 0],
            ['path' => '/tv/c.mkv', 'listed_path' => '/tv/c.mkv', 'unit_id' => 0],
            ['path' => '/tv/d.mkv', 'listed_path' => '/tv/d.mkv', 'unit_id' => 0],
            ['path' => '/tv/moved/g.mkv', 'listed_path' => '/tv/g.mkv', 'unit_id' => 0],
        ], self::assertSucceeded($this->history->foundFilesOfDryRun(1)));
        self::assertSame(['files' => 4, 'units' => 0], self::assertSucceeded($this->history->foundCountsOfDryRun(1)));

        self::assertSucceeded($this->leftOut->choose(1, $seqOfF, false, false));
        self::assertSame(['files' => [], 'units' => []], self::assertSucceeded($this->leftOut->of(1)));
        self::assertSame(['files' => 5, 'units' => 0], self::assertSucceeded($this->history->foundCountsOfDryRun(1)));
    }

    /**
     * A run that reports by title takes every file of a title that holds a file it would change,
     * the unchanged ones too, because the task works on the title, and leaves out a title whose
     * files it would not change and a title a person left out.
     */
    public function testATitleRunTakesWholeTitlesLessTheTitlesLeftOut(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension) VALUES
            (911, '/tv/A/1.mkv', '1.mkv', 'mkv'), (912, '/tv/A/2.mkv', '2.mkv', 'mkv'),
            (921, '/tv/B/1.mkv', '1.mkv', 'mkv'), (931, '/tv/C/1.mkv', '1.mkv', 'mkv')");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, file_path, status, effect) VALUES
            (1, 911, '/tv/A/1.mkv', 'evaluated', 'would_change'),
            (1, 912, '/tv/A/2.mkv', 'evaluated', NULL),
            (1, 921, '/tv/B/1.mkv', 'evaluated', NULL),
            (1, 931, '/tv/C/1.mkv', 'evaluated', 'would_change')");
        $this->listSeededJobFiles($this->db);
        $this->db->exec('UPDATE runtime.job_listed_files SET unit_id = CASE media_file_id WHEN 921 THEN 11 WHEN 931 THEN 12 ELSE 10 END WHERE job_id = 1');

        self::assertSame(['files' => 3, 'units' => 2], self::assertSucceeded($this->history->foundCountsOfDryRun(1)));
        self::assertSucceeded($this->leftOut->choose(1, 12, true, true));

        self::assertSame([
            ['path' => '/tv/A/1.mkv', 'listed_path' => '/tv/A/1.mkv', 'unit_id' => 10],
            ['path' => '/tv/A/2.mkv', 'listed_path' => '/tv/A/2.mkv', 'unit_id' => 10],
        ], self::assertSucceeded($this->history->foundFilesOfDryRun(1)));
        self::assertSame(['files' => 2, 'units' => 1], self::assertSucceeded($this->history->foundCountsOfDryRun(1)));
        self::assertSame(['files' => [], 'units' => [12]], self::assertSucceeded($this->leftOut->of(1)));
    }
}
