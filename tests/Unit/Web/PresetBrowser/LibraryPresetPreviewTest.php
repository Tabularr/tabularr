<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PresetBrowser;

use App\Config\Model\LibraryKind;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaTable\Fields\HeaderLabelWidth;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Models\MediaQueryState;
use App\Web\PresetBrowser\LibraryDrawTurn;
use App\Web\PresetBrowser\LibraryPresetPreview;
use App\Web\PresetPreview\EverySourceVisible;
use App\Web\PresetPreview\PreviewLibrary;
use App\Web\PresetPreview\ShippedExtensionGroups;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowColumnResolver;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use PresetSite\Preview\LibrarySeeder;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds that a preset drawn on the person's library counts the files the Media Table shows, which leaves
 * out the files in a work folder, and that one drawing runs at a time.
 */
final class LibraryPresetPreviewTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SharedCountsOnTheDatabase;

    private string $lock;

    private PreviewLibrary $library;

    private LibraryPresetPreview $preview;

    /** How many reads went through the Media page's request, which reads its kept filter sets. */
    private int $tableReads = 0;

    protected function setUp(): void
    {
        $logger = new SpyLogger();
        $this->library = new PreviewLibrary(new SqliteConnection(':memory:'));
        (new CurrentSchema($this->library, new SchemaDdlOperations($this->library, $logger)))->create();
        /** @var array{titles: array<string, array<string, mixed>>, files: list<array<string, mixed>>} $rows */
        $rows = require dirname(__DIR__, 4) . '/presets/library.php';
        (new LibrarySeeder($this->library->getDb(), 1_790_000_000))->seed($rows);
        $runners = new SqliteRunnerFactory();
        $lookups = new MediaManagerLookupRepository($this->library, $logger, $runners);
        $enrichment = new MediaRowEnrichmentRepository($this->library, $logger, $runners);
        $results = new ResultHandler($logger);
        $this->lock = $this->createTemporaryDirectory('library-draw') . '/library-draw.lock';
        $main = new class ($this->library->getDb()) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $connection) {}

            #[\Override]
            public function getDb(): SqliteConnection
            {
                return $this->connection;
            }
        };
        $this->preview = new LibraryPresetPreview(
            $this->library,
            $runners,
            $logger,
            $enrichment,
            new MediaRowColumnResolver(new SystemMonotonicClock(), $logger, $results, $enrichment, $lookups, new FilterConditionBuilder()),
            new MediaFilterRuleResolver($lookups, $logger, new ShippedExtensionGroups(), new EverySourceVisible()),
            $results,
            new LibraryDrawTurn($this->lock),
            new CalculatedRollupMaterializer(new SystemMonotonicClock(), $main, $runners, $logger, $results, new MediaTableQueryBuilder(), new ConnectionChangeProbe($main, $runners, $logger, $results), \Tests\Support\Web\SharedQuerySetsFixture::store($main, $logger)),
            $this->table(),
            $this->sharedCounts($main, $logger),
        );
    }

    protected function tearDown(): void
    {
        $this->library->getDb()->close();
    }

    public function testFilesInAWorkFolderAreNeitherFoundNorCounted(): void
    {
        $mkv = ['rules' => [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'enabled' => true]]];
        $before = $this->preview->draw('filter', $mkv)->getValue();
        $db = $this->library->getDb();
        $db->exec("INSERT INTO libraries (id, config_key, name, description, kind) VALUES (900, 'staging', 'Staging', '', '" . LibraryKind::WorkFolder->value . "')");
        $db->exec("UPDATE media_files SET library_id = 900 WHERE id IN (SELECT id FROM media_files WHERE file_extension = 'mkv' ORDER BY id LIMIT 3)");

        $after = $this->preview->draw('filter', $mkv)->getValue();

        self::assertGreaterThan(3, $before['found']);
        self::assertSame([$before['found'] - 3, $before['total'] - 3], [$after['found'], $after['total']], 'A work folder\'s files were counted, which the Media Table hides.');
    }

    /** A column preset is drawn as it is, its first column whatever it is, over up to a hundred files. */
    /**
     * SPEED-HUNT 5: the library's total is stored, so a drawing after the first counts no file for
     * it, and a write to the files has it counted again.
     */
    public function testTheLibrarysTotalIsStoredAndCountedAgainAfterAWrite(): void
    {
        $db = $this->library->getDb();
        $total = $this->preview->total()->getValue();
        $counts = static fn(array $runs): array => array_values(array_filter(array_keys($runs), static fn(string $sql): bool => str_contains($sql, 'COUNT(') && str_contains($sql, 'media_files')));

        [$stored, $runs] = $db->countingStatements(fn(): int => $this->preview->total()->getValue());
        self::assertSame($total, $stored);
        self::assertSame([], $counts($runs), 'The stored total is read, not counted.');

        $db->exec("UPDATE media_files SET deleted_at = '2026-12-05' WHERE id = (SELECT MIN(id) FROM media_files WHERE deleted_at IS NULL)");
        [$after, $runs] = $db->countingStatements(fn(): int => $this->preview->total()->getValue());
        self::assertSame($total - 1, $after);
        self::assertNotSame([], $counts($runs), 'A write to the files has the total counted again.');
    }

    public function testAColumnPresetIsDrawnWithItsOwnColumnsOverAHundredFiles(): void
    {
        $columns = [['key' => 'file.file_size', 'width' => '90px'], ['key' => 'file.filename', 'width' => '320px'], ['key' => 'file.file_extension']];

        $drawn = $this->preview->draw('column', $columns)->getValue();

        $total = (int) $this->library->getDb()->querySingle('SELECT COUNT(*) FROM media_files');
        self::assertSame(['file.file_size', 'file.filename', 'file.file_extension'], self::headerKeys($drawn['table_html']));
        self::assertStringContainsString('<col style="--col:320px">', $drawn['table_html']);
        self::assertSame(min($total, LibraryPresetPreview::ROWS), substr_count($drawn['table_html'], '<tr class="media-row"'), 'The drawing showed a few files, not about a screen of the table.');
        self::assertSame(100, LibraryPresetPreview::ROWS);
    }

    /** An Auto column is as wide as it opens in the Media Table, and never narrower than its header. */
    public function testAnAutoColumnIsDrawnAsWideAsItOpensAndShowsItsWholeHeader(): void
    {
        $columns = [['key' => 'title.release_year', 'label' => 'Year', 'width' => 'auto'], ['key' => 'plex_file.file_accessible', 'label' => 'Plex Accessible', 'width' => 'auto']];

        $html = $this->preview->draw('column', $columns)->getValue()['table_html'];

        self::assertStringContainsString('<col style="--col:70px"><col style="--col:' . HeaderLabelWidth::header('Plex Accessible') . 'px">', (string) preg_replace('/\s*\n\s*/', '', $html));
        self::assertGreaterThan(120, HeaderLabelWidth::header('Plex Accessible'));
    }

    /** A column or filter preset is drawn with the style presets the person's Media page has on, as their table draws it. */
    public function testAColumnOrFilterPresetIsDrawnWithTheStylesThePageHasOn(): void
    {
        $columns = [['key' => 'file.filename'], ['key' => 'file.file_extension']];
        $mkv = ['rules' => [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'enabled' => true]]];

        $plain = $this->preview->draw('column', $columns)->getValue();
        $column = $this->preview->draw('column', $columns, '', self::markingMkv())->getValue();
        $filter = $this->preview->draw('filter', $mkv, '', self::markingMkv())->getValue();

        self::assertStringNotContainsString('style-red', $plain['table_html']);
        self::assertStringContainsString('style-red', $column['table_html'], 'A column preset was drawn without the page\'s styles.');
        self::assertStringContainsString('style-red', $filter['table_html'], 'A filter preset was drawn without the page\'s styles.');
    }

    /**
     * A filter's rules are read through the Media page's request, so a rule that compares a file
     * with the other files of its title reads the filter set the page keeps. A style's hundreds of
     * conditions, and a column preset with no rules, read the rollups alone.
     */
    public function testAFiltersRulesReadTheFilterSetsTheMediaPageKeeps(): void
    {
        self::assertTrue($this->preview->draw('style', self::mkvStyle())->isSuccess());
        self::assertTrue($this->preview->draw('column', [['key' => 'file.filename']])->isSuccess());
        self::assertSame(0, $this->tableReads);

        $filter = $this->preview->draw('filter', ['rules' => [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'enabled' => true]]]);

        self::assertTrue($filter->isSuccess(), $filter->getMessage());
        self::assertSame(2, $this->tableReads, 'The count and the page of a filter did not read the kept filter sets.');
    }

    /**
     * A style most files meet is counted only up to its cap, because the whole count of a large
     * library took 20 s and more, and the library's first files are drawn with its styles. A style
     * that meets fewer files is counted in full and draws the files it marks.
     */
    public function testAStyleMetPastItsCapIsCountedToTheCapAndDrawsTheLibrarysFirstFiles(): void
    {
        $db = $this->library->getDb();
        $copied = array_values(array_diff($this->column("SELECT name FROM pragma_table_info('media_files')"), ['id', 'file_path', 'filename', 'file_extension']));
        $db->exec('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . LibraryPresetPreview::MARKED_CAP . ')'
            . ' INSERT INTO media_files (file_path, filename, file_extension, ' . implode(', ', $copied) . ')'
            . " SELECT '/zz/extra ' || n.i || '.avi', 'extra ' || n.i || '.avi', 'avi', " . implode(', ', array_map(static fn(string $name): string => 'f.' . $name, $copied))
            . ' FROM n, media_files f WHERE f.id = (SELECT MIN(id) FROM media_files)');
        $total = (int) $db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL');
        $mkvFiles = (int) $db->querySingle("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_extension = 'mkv'");
        $every = ['version' => 2, 'styles' => [['id' => 'named', 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'is_not_null', 'values' => [], 'decoration' => ['textColor' => 'style-red'], 'when' => []]]];

        $past = $this->preview->draw('style', $every)->getValue();
        $under = $this->preview->draw('style', self::mkvStyle())->getValue();

        self::assertSame([true, LibraryPresetPreview::MARKED_CAP, $total], [$past['more'], $past['found'], $past['total']]);
        self::assertSame(LibraryPresetPreview::ROWS, substr_count($past['table_html'], '<tr class="media-row"'));
        self::assertStringContainsString('style-red', $past['table_html']);
        $first = $this->column('SELECT filename FROM media_files WHERE deleted_at IS NULL ORDER BY file_path LIMIT ' . LibraryPresetPreview::ROWS);
        preg_match_all('~<span class="style-deco"[^>]*>([^<]+)</span>~', $past['table_html'], $drawn);
        $names = array_map(html_entity_decode(...), $drawn[1]);
        sort($first);
        sort($names);
        self::assertSame($first, $names, 'The drawing was not of the library\'s first files in path order, each with the style on it.');
        self::assertSame([false, $mkvFiles], [$under['more'], $under['found']]);
        self::assertStringNotContainsString('.avi', $under['table_html'], 'A style under its cap drew files it does not mark.');
    }

    /**
     * "More than 1,000" shows for a style that marks one file past the cap and not for one that
     * marks the cap exactly, and a filter or column preset always says how many files it finds,
     * because only a style's count stops at the cap.
     */
    public function testOnlyAStyleThatMarksMoreThanItsCapSaysMoreThan(): void
    {
        $db = $this->library->getDb();
        $copied = array_values(array_diff($this->column("SELECT name FROM pragma_table_info('media_files')"), ['id', 'file_path', 'filename', 'file_extension']));
        $add = static fn(int $count, string $from): bool => $db->exec('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . $count . ')'
            . ' INSERT INTO media_files (file_path, filename, file_extension, ' . implode(', ', $copied) . ')'
            . " SELECT '/zz/" . $from . " ' || n.i || '.ogm', '" . $from . " ' || n.i || '.ogm', 'ogm', " . implode(', ', array_map(static fn(string $name): string => 'f.' . $name, $copied))
            . ' FROM n, media_files f WHERE f.id = (SELECT MIN(id) FROM media_files)');
        self::assertSame(0, (int) $db->querySingle("SELECT COUNT(*) FROM media_files WHERE file_extension = 'ogm'"));
        $ogm = ['version' => 2, 'styles' => [['id' => 'ogm', 'columns' => [['source' => 'file', 'field' => 'file_extension']], 'operator' => 'eq', 'values' => ['ogm'], 'decoration' => ['textColor' => 'style-red'], 'when' => []]]];
        $ogmFilter = ['rules' => [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['ogm'], 'enabled' => true]]];
        $columns = [['key' => 'file.filename'], ['key' => 'file.file_extension']];

        self::assertTrue($add(LibraryPresetPreview::MARKED_CAP, 'at'));
        $atCap = $this->preview->draw('style', $ogm)->getValue();
        self::assertSame([false, LibraryPresetPreview::MARKED_CAP], [$atCap['more'], $atCap['found']], 'A style that marks the cap exactly said more than.');

        self::assertTrue($add(1, 'past'));
        $total = (int) $db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL');
        $past = $this->preview->draw('style', $ogm)->getValue();
        $filter = $this->preview->draw('filter', $ogmFilter)->getValue();
        $column = $this->preview->draw('column', $columns)->getValue();

        self::assertSame([true, LibraryPresetPreview::MARKED_CAP], [$past['more'], $past['found']]);
        self::assertSame([false, LibraryPresetPreview::MARKED_CAP + 1], [$filter['more'], $filter['found']], 'A filter preset stopped counting at the cap.');
        self::assertSame([false, $total, $total], [$column['more'], $column['found'], $column['total']], 'A column preset stopped counting at the cap.');
        self::assertGreaterThan(LibraryPresetPreview::MARKED_CAP, $total);
    }

    /**
     * A style under its cap is tested once: its count names the files it marks, and the drawing
     * reads those files by their ids rather than run the style's statement again, which on a
     * library of more than 500,000 files cost the style's whole time a second time.
     */
    public function testAStyleUnderItsCapRunsItsStatementOnce(): void
    {
        [$drawn, $runs] = $this->library->getDb()->countingStatements(fn(): Result => $this->preview->draw('style', self::mkvStyle()));

        self::assertTrue($drawn->isSuccess(), $drawn->getMessage());
        self::assertFalse(Cast::toStringKeyedArray($drawn->getValue())['more'] ?? true);
        $tested = array_filter($runs, static fn(string $sql): bool => preg_match('~\bfile_extension"?\s*(?:=|IN\s*\()\s*:~i', $sql) === 1, ARRAY_FILTER_USE_KEY);
        self::assertSame(1, array_sum($tested), "The style's statement ran more than once:\n" . implode("\n", array_keys($tested)));
    }

    /** A Media table whose request reads the rules as they are, with no kept set. */
    private function table(): MediaTableRepository
    {
        $table = self::createStub(MediaTableRepository::class);
        $table->method('inFolderRequest')->willReturnCallback(
            /** @param \Closure(MediaQueryState): Result<mixed> $read */
            function (MediaQueryState $state, array $keys, \Closure $read): Result {
                $this->tableReads++;
                $result = $read($state);
                self::assertInstanceOf(Result::class, $result);

                return $result;
            },
        );

        return $table;
    }

    /**
     * The first column of each row a statement reads, as text.
     *
     * @return list<string>
     */
    private function column(string $sql): array
    {
        $result = $this->library->getDb()->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $values[] = Cast::toString($row[0] ?? null);
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private static function mkvStyle(): array
    {
        return ['version' => 2, 'styles' => [['id' => 'mkv', 'columns' => [['source' => 'file', 'field' => 'file_extension']], 'operator' => 'eq', 'values' => ['mkv'], 'decoration' => ['textColor' => 'style-red'], 'when' => []]]];
    }

    /** The evaluator of a page that has on one style preset, which draws the extension mkv in red. */
    private static function markingMkv(): StyleEvaluator
    {
        return new StyleEvaluator(
            [new UiPreset(7, 'style', 'Marks', false, false, UiPresetRepository::sanitizedConfig('style', self::mkvStyle()), '', '')],
            new EverySourceVisible(),
            extensionGroups: (new ShippedExtensionGroups())->getMergedGroups(),
        );
    }

    /** A drawing its page dropped stops before its next step, so it holds no worker for a page left behind. */
    public function testADroppedDrawingStops(): void
    {
        $turn = new LibraryDrawTurn($this->lock);
        $turn->drop('0123456789abcdef-4');

        $dropped = $this->preview->draw('filter', ['rules' => []], '0123456789abcdef-4');
        $kept = $this->preview->draw('filter', ['rules' => []], '0123456789abcdef-5');

        self::assertTrue($dropped->isFailure());
        self::assertStringContainsString('dropped', $dropped->getMessage());
        self::assertTrue($kept->isSuccess());
    }

    /** A page's newer drawing drops the page's older one, and another page's drawing is never dropped. */
    public function testANewerDrawingOfThePageDropsTheOlderOne(): void
    {
        $held = fopen($this->lock, 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));
        file_put_contents(dirname($this->lock) . '/' . LibraryDrawTurn::HOLDER_FILE_NAME, '0123456789abcdef-1');
        $turn = new LibraryDrawTurn($this->lock, 100);

        $other = $turn->hold(static fn(): Result => Result::success(), 'fedcba9876543210-1');
        self::assertFalse($turn->isDropped('0123456789abcdef-1'), 'Another page dropped a drawing it does not own.');
        $same = $turn->hold(static fn(): Result => Result::success(), '0123456789abcdef-2');
        flock($held, LOCK_UN);
        fclose($held);

        self::assertTrue($other->isFailure());
        self::assertTrue($turn->isDropped('0123456789abcdef-1'), 'The older drawing of the page was left to run.');
        self::assertTrue($same->isFailure(), 'The older drawing still held the turn when the wait ended, so the newer one waited and gave up.');
        self::assertFalse($turn->isDropped('not an id'));
    }

    /** @return list<string> */
    private static function headerKeys(string $html): array
    {
        preg_match_all('/<th data-column-key="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    public function testASecondDrawingIsRefusedWhileOneRuns(): void
    {
        $held = fopen($this->lock, 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));

        $refused = $this->preview->draw('filter', ['rules' => []]);
        flock($held, LOCK_UN);
        fclose($held);
        $drawn = $this->preview->draw('filter', ['rules' => []]);

        self::assertTrue($refused->isFailure(), 'Two drawings on the library ran at once.');
        self::assertStringContainsString('another preset', $refused->getMessage());
        self::assertTrue($drawn->isSuccess());
    }
}
