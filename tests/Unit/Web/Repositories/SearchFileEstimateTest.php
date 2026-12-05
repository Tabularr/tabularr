<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Models\MediaQueryState;
use App\Web\Repositories\SearchFileEstimate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Web/Repositories/SearchFileEstimate.php
 *
 * A search finds few files when the index of the file names holds one of its words in fewer names
 * than {@see SearchFileEstimate::FEW_FILES}, or when it names an id. A search with no word the index
 * can look up, and one whose count fails, is read as finding many, which reads its page the way it
 * was read before the index.
 */
final class SearchFileEstimateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('search-file-estimate');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $this->logger = new SpyLogger();
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $this->logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $this->logger)))->create();
        self::assertTrue($this->db->exec("INSERT INTO libraries (id, name) VALUES (1, 'Videos')"));
        self::assertTrue($this->db->exec("INSERT INTO media_files (library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/m/Batman (1989).mkv', 'Batman (1989).mkv', 'mkv', 1, 1, 'now'),
            (1, '/m/The Office - S01E01.mkv', 'The Office - S01E01.mkv', 'mkv', 1, 1, 'now')"), $this->db->lastErrorMsg());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testASearchOfAWordFewNamesHoldFindsFewFiles(): void
    {
        self::assertTrue($this->estimate()->findsFewFiles($this->state('batman')));
        self::assertTrue($this->estimate()->findsFewFiles($this->state('the office')));
        self::assertTrue($this->estimate()->findsFewFiles($this->state('1989')), 'a year is looked up as a word of the name');
    }

    public function testASearchThatNamesAnIdFindsFewFiles(): void
    {
        self::assertTrue($this->estimate()->findsFewFiles($this->state('tvdb:456')));
    }

    public function testNoSearchAndASearchOfNoWordTheIndexCanLookUpFindMany(): void
    {
        self::assertFalse($this->estimate()->findsFewFiles($this->state('')));
        self::assertFalse($this->estimate()->findsFewFiles($this->state('hd')), 'a word of two letters holds no trigram');
    }

    public function testACountThatFailsReadsAsMany(): void
    {
        $estimate = $this->estimate();
        self::assertTrue($this->db->exec('DROP TABLE fts5_search_file_names'), $this->db->lastErrorMsg());

        self::assertFalse($estimate->findsFewFiles($this->state('batman')));
        self::assertNotSame([], $this->logger->entries, 'The failure is logged.');
    }

    private function estimate(): SearchFileEstimate
    {
        return new SearchFileEstimate($this->main, $this->logger, new SqliteRunnerFactory(), new ResultHandler($this->logger));
    }

    private function state(string $search): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = $search;

        return $state;
    }
}
