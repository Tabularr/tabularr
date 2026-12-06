<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\Scanner\FileNameIndexPause;
use App\Library\Scanner\NullRowUpdatePublisher;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\ScanStart;
use App\Web\Query\MediaTableSearchCandidates;
use App\Web\Query\SearchQueryParser;

use function DI\autowire;

use Override;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A library scan that adds more new files than the limit, five here, writes them without the
 * index of the file names and builds the index once when its walk ends, and a scan that ended
 * without building it leaves it to the next. See FileNameIndexPause.
 */
final class FileNameIndexPauseTest extends ControllerDatabaseTest
{
    /** @var array{indexed: int, files: int}|null The counts when the walk ended, before the build. */
    public static ?array $atWalkEnd = null;

    #[Override]
    protected function setUp(): void
    {
        self::$atWalkEnd = null;
        parent::setUp();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function definitionOverrides(): array
    {
        $other = $this->root . '/Other';
        if (!is_dir($other)) {
            mkdir($other, 0777, true);
        }

        // Two libraries, so the walk plans its slices from the paths it is given.
        return [
            FileNameIndexPause::class => autowire(WalkEndRecordingPause::class)->constructorParameter('asideAfterFiles', 5),
            LibraryRegistry::class => FixedLibraryRegistry::of([
                new Library('library', 'Library', '', [new LibraryPath($this->libraryPath, 'series', 1, null, false)]),
                new Library('other', 'Other', '', [new LibraryPath($other, 'series', 1, null, false)]),
            ]),
        ];
    }

    public function testAWalkPastTheLimitWritesItsFilesWithoutTheIndexAndBuildsItWhenItEnds(): void
    {
        $this->layFiles('Show', 12);
        $filesBefore = $this->files();

        $this->walk();

        $end = self::$atWalkEnd;
        self::assertNotNull($end, 'The walk ended through the pause.');
        self::assertGreaterThanOrEqual($filesBefore + 12, $end['files'], 'The walk wrote its twelve new files.');
        self::assertGreaterThanOrEqual(12 - 5, $end['files'] - $end['indexed'], 'The files the walk wrote past the limit of five were not in the index when it ended.');
        self::assertSame($this->files(), $this->indexedFiles(), 'The walk built the index of every file when it ended.');
        self::assertFalse($this->service(FileNameIndexPause::class)->isSetAside(), 'The triggers are back.');
        self::assertSame(12, $this->namesHolding('S01E'));
    }

    public function testAWalkUnderTheLimitKeepsTheTriggers(): void
    {
        $this->layFiles('Show', 3);

        $this->walk();

        $end = self::$atWalkEnd;
        self::assertNotNull($end);
        self::assertSame($end['files'], $end['indexed'], 'Each new file went into the index as it was written.');
        self::assertFalse($this->service(FileNameIndexPause::class)->isSetAside());
    }

    public function testAWalkThatDiedLeavesTheIndexForTheNextWalkToBuild(): void
    {
        $this->service(FileNameIndexPause::class)->beforeNewFiles(0, 6);
        self::assertTrue($this->service(FileNameIndexPause::class)->isSetAside());
        $this->seedFile(50, 1, $this->libraryPath . '/Example/late episode.mkv');
        self::assertSame(3, $this->indexedFiles());

        // A new process: the walk that set the index aside is gone.
        $next = new FileNameIndexPause(
            $this->service(\App\Core\Database\MainDatabase::class),
            $this->service(\App\Library\Files\MediaWriteTransaction::class),
            $this->service(\App\Core\Logging\LoggerInterface::class),
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->service(\App\Core\Database\SqliteRunnerFactory::class),
        );
        $built = $next->beginWalk();

        self::assertTrue($built->isSuccess() && $built->getValue() === true, $built->getMessage());
        self::assertSame(4, $this->indexedFiles());
        self::assertFalse($next->isSetAside());
        self::assertSame(1, $this->namesHolding('late episode'));
        self::assertFalse($next->beginWalk()->getValue(), 'An index in step is not built again.');
    }

    /**
     * An update stops the service, and with it a scan that has the index set aside, and its
     * migration then brings the schema to its current shape. That leaves the triggers missing, so
     * the runner's start or the next scan still builds the index, and a file the scan wrote
     * meanwhile is found once later files have gone into the index past it.
     */
    public function testAnUpdateWhileTheIndexIsSetAsideLeavesItForTheNextBuild(): void
    {
        $pause = $this->service(FileNameIndexPause::class);
        $pause->beforeNewFiles(0, 6);
        $this->seedFile(50, 1, $this->libraryPath . '/Example/Zebra Crossing.mkv');

        $mainDatabase = $this->service(MainDatabase::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $this->service(LoggerInterface::class))))->ensure();

        self::assertTrue($pause->isSetAside(), 'The schema sweep of an update leaves the index set aside for its build.');
        $built = $pause->rebuildIfSetAside();
        self::assertTrue($built->isSuccess() && $built->getValue() === true, $built->getMessage());
        $this->seedFile(60, 1, $this->libraryPath . '/Example/Later file.mkv');
        self::assertContains(50, $this->searchIds('zebra'), 'The file the scan wrote while the index was set aside is found.');
        self::assertContains(60, $this->searchIds('later'));
    }

    public function testTheSearchFindsAFileTheIndexDoesNotHoldYet(): void
    {
        $this->service(FileNameIndexPause::class)->beforeNewFiles(0, 6);
        $this->seedFile(50, 1, $this->libraryPath . '/Example/Zebra Crossing.mkv');

        $alloc = new SqlPlaceholderAllocator();
        $conditions = MediaTableSearchCandidates::of((new SearchQueryParser())->parse('zebra'), 'zebra', $alloc);
        self::assertNotSame([], $conditions);
        $stmt = $this->db->prepare('SELECT mf.id FROM media_files mf WHERE ' . $conditions[0]->sql);
        self::assertNotFalse($stmt);
        foreach ($conditions[0]->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = Cast::toInt($row[0]);
        }

        self::assertContains(50, $ids, 'The search reads the file the index does not hold yet.');
    }

    /** @return list<int> The files the Media Table's search for `$word` reads. */
    private function searchIds(string $word): array
    {
        $conditions = MediaTableSearchCandidates::of((new SearchQueryParser())->parse($word), $word, new SqlPlaceholderAllocator());
        self::assertNotSame([], $conditions);
        $stmt = $this->db->prepare('SELECT mf.id FROM media_files mf WHERE ' . $conditions[0]->sql);
        self::assertNotFalse($stmt);
        foreach ($conditions[0]->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = Cast::toInt($row[0]);
        }

        return $ids;
    }

    private function walk(): void
    {
        $progress = $this->service(ScanProgressReporterFactory::class)->create(ScanGates::scan(), new RecordingScanProgressListener());
        $progress->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $this->service(ScannedFilePipeline::class)->reconcile(
            new NullRowUpdatePublisher(),
            $progress,
            new ScanScope([$this->libraryPath], walkAsNamed: true),
            start: ScanStart::Person,
        );
    }

    private function layFiles(string $folder, int $count): void
    {
        mkdir($this->libraryPath . '/' . $folder);
        for ($episode = 1; $episode <= $count; $episode++) {
            $path = sprintf('%s/%s/%s - S01E%02d - episode.mkv', $this->libraryPath, $folder, $folder, $episode);
            file_put_contents($path, 'fixture');
            // A file written moments ago may still be copying, and the walk leaves it for later.
            touch($path, 1);
        }
        foreach (['episode.mkv', 'old.mkv', 'unscanned.mkv'] as $seeded) {
            file_put_contents($this->libraryPath . '/Example/' . $seeded, 'fixture');
            touch($this->libraryPath . '/Example/' . $seeded, 1);
        }
    }

    private function files(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files');
    }

    private function indexedFiles(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM fts5_search_file_names_docsize');
    }

    private function namesHolding(string $words): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM fts5_search_file_names WHERE fts5_search_file_names MATCH :q');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':q', '"' . $words . '"', SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);

        return $row === false ? 0 : Cast::toInt($row[0]);
    }
}

/** Records what the index held when the walk ended, before it is built again. */
final class WalkEndRecordingPause extends FileNameIndexPause
{
    #[Override]
    public function endWalk(): \App\Core\Models\Result
    {
        /** @var MainDatabase $mainDatabase */
        $mainDatabase = (new \ReflectionProperty(FileNameIndexPause::class, 'mainDatabase'))->getValue($this);
        $db = $mainDatabase->getDb();
        FileNameIndexPauseTest::$atWalkEnd = [
            'indexed' => (int) $db->querySingle('SELECT COUNT(*) FROM fts5_search_file_names_docsize'),
            'files' => (int) $db->querySingle('SELECT COUNT(*) FROM media_files'),
        ];

        return parent::endWalk();
    }
}
