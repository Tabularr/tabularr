<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Database\MainDatabase;
use App\Core\Database\MainDatabasePermit;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\Cast;
use App\Core\Utils\CsvWriter;
use App\Kernel\Definitions\BackupDefinitions;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Kernel\Definitions\CoreDefinitions;
use App\Kernel\Definitions\LibraryDefinitions;
use App\Kernel\Definitions\MediaInfoDefinitions;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Kernel\Definitions\MediaProcessingDefinitions;
use App\Kernel\Definitions\MediaServerDefinitions;
use App\Kernel\Definitions\MetadataProviderDefinitions;
use App\Kernel\Definitions\RealtimeDefinitions;
use App\Kernel\Definitions\TasksDefinitions;
use App\Kernel\Definitions\UpdatesDefinitions;
use App\Kernel\Definitions\WebDefinitions;
use App\Tasks\System\ViewExport\MediaViewRows;
use App\Tasks\System\ViewExport\ViewExportCounts;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaViewCsvRows;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Exports a table view over a migrated library while a second connection adds, removes, and
 * changes files between its blocks.
 */
final class MediaViewExportTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Two and a half blocks, so a change after a block reaches rows read and rows still to read. */
    private const int FILES = 2 * MediaViewCsvRows::BLOCK_ROWS + 500;

    private string $root;
    private Container $container;
    private SqliteConnection $db;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        // Nothing publishes, because the hub would be this computer's port 7676, which an installed Tabularr may hold.
        putenv('MERCURE_PUBLISH_ENABLED=0');
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('media-view-export'));
        foreach (['log', 'db', 'trash', 'temp', 'media'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        $loaded = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        self::assertTrue($loaded->isSuccess(), $loaded->getMessage());
        $config = $loaded->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        foreach (['log_dir' => 'log', 'db_dir' => 'db', 'trash_dir' => 'trash', 'temp_dir' => 'temp', 'transcode_dir' => 'temp'] as $key => $directory) {
            $global[$key] = $this->root . '/' . $directory;
        }
        $config['global_config'] = $global;
        $config['connections'] = [];
        $config['libraries'] = [];
        file_put_contents($this->root . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root . '/data');
        AppDataRoot::resetForTests();
        $this->container = new Container(array_merge(
            BackupDefinitions::definitions(),
            ConnectionsDefinitions::definitions(),
            CoreDefinitions::definitions(),
            MediaInfoDefinitions::definitions(),
            LibraryDefinitions::definitions(),
            MediaServerDefinitions::definitions(),
            MetadataProviderDefinitions::definitions(),
            MediaProcessingDefinitions::definitions(),
            RealtimeDefinitions::definitions(),
            TasksDefinitions::definitions(),
            UpdatesDefinitions::definitions(),
            WebDefinitions::definitions(),
            MediaManagerDefinitions::definitions(),
        ));
        $this->container->set(Config::class, new Config(['silent' => true, 'write-log-file' => false, 'formatting' => false], $this->root . '/config.json'));
        $permit = $this->container->get(MainDatabasePermit::class);
        self::assertInstanceOf(MainDatabasePermit::class, $permit);
        $permit->allowNew();
        $database = $this->container->get(MainDatabase::class);
        self::assertInstanceOf(MainDatabase::class, $database);
        $this->db = $database->getDb();
        $migrator = $this->container->get(SchemaMigrator::class);
        self::assertInstanceOf(SchemaMigrator::class, $migrator);
        $migrator->migrate();
        $this->db->exec('BEGIN');
        for ($i = 1; $i <= self::FILES; $i++) {
            $this->addFile(self::path($i), $i);
        }
        $this->db->exec('COMMIT');
    }

    protected function tearDown(): void
    {
        try {
            $this->db->close();
            unset($this->container);
            gc_collect_cycles();
        } finally {
            putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
            putenv('MERCURE_PUBLISH_ENABLED');
            AppDataRoot::resetForTests();
        }
    }

    /**
     * Files before and after the block being read are removed, added, renamed, and moved out of
     * the filter after each block, and every file the view held at the start is written once. No
     * block leaves a read open, so each write is checkpointed whole and the WAL is emptied.
     */
    public function testEveryRowOfTheViewIsWrittenOnceWhileTheLibraryChanges(): void
    {
        $step = 0;
        $writer = new \SQLite3($this->root . '/db/tabularr.db');
        $writer->busyTimeout(2000);
        foreach ([
            'view=flat&sort=file.file_path&dir=asc',
            'view=flat&sort=filename&dir=desc',
            'view=folder&sort=filename&dir=asc',
            'view=flat&sort=size&dir=asc&temp_filters=' . rawurlencode('[{"source":"file","field":"file_size","operator":"gt","values":["0"],"logic":"and"}]'),
            'view=flat&sort=file.file_path&dir=asc&q=file',
            'view=flat&sort=duration&dir=desc',
        ] as $view) {
            $before = $this->shown($view);
            $blocks = 0;
            $checkpoints = [];

            $during = $this->export($view, static function (int $done) use ($writer, &$step, &$blocks, &$checkpoints): void {
                $blocks++;
                $step += 10;
                foreach (array_filter([$step, $done + $step, self::FILES - $step], static fn(int $id): bool => $id < self::FILES) as $id) {
                    $writer->exec("UPDATE media_files SET deleted_at = '2026-11-23 00:00:00', deleted_reason = 'deleted' WHERE id = " . $id);
                    $writer->exec("UPDATE media_files SET deleted_at = '2026-11-23 00:00:00', deleted_reason = 'changed' WHERE id = " . ($id + 1));
                    self::insertWith($writer, self::path($id + 1), 9_999_999);
                    self::insertWith($writer, '/media/Show 00/00 added file ' . $step . ' ' . $id . '.mkv', 0);
                    self::insertWith($writer, '/media/Show 99/99 added file ' . $step . ' ' . $id . '.mkv', 9_999_999);
                    self::assertSame(2, $writer->querySingle('SELECT COUNT(*) FROM media_files WHERE id IN (' . $id . ', ' . ($id + 1) . ') AND deleted_at IS NOT NULL'));
                }
                $checkpoint = $writer->querySingle('PRAGMA wal_checkpoint(TRUNCATE)', true);
                $checkpoints[] = is_array($checkpoint) ? $checkpoint : [];
            });

            self::assertGreaterThan(2 * MediaViewCsvRows::BLOCK_ROWS, count($before), $view);
            self::assertSame(3, $blocks, $view);
            self::assertSame($before, $during['names'], $view);
            self::assertEquals(new ViewExportCounts(count($before), 0), $during['counts'], $view);
            self::assertSame(array_fill(0, 3, ['busy' => 0, 'log' => 0, 'checkpointed' => 0]), $checkpoints, $view);
        }
        $writer->close();
    }

    /** A purge deletes the row itself, so the file has nothing to say and the run counts it. */
    public function testAPurgedFileIsCountedRatherThanWritten(): void
    {
        $view = 'view=flat&sort=file.file_path&dir=asc';
        $expected = $this->export($view, static fn(): null => null)['names'];
        $purged = [5, self::FILES - 7, self::FILES - 3];

        $during = $this->export($view, function (int $done) use ($purged): void {
            if ($done === MediaViewCsvRows::BLOCK_ROWS) {
                $this->db->exec('DELETE FROM media_files WHERE id IN (' . implode(',', $purged) . ')');
            }
        });

        unset($expected[self::FILES - 8], $expected[self::FILES - 4]);
        self::assertSame(array_values($expected), $during['names']);
        self::assertSame(2, $during['counts']->purged);
        self::assertSame(self::FILES - 2, $during['counts']->rows);
    }

    /** A purge that lands while the list is still reading its sort values is counted like a later one. */
    public function testAFilePurgedWhileTheListIsOrderedIsCounted(): void
    {
        $expected = $this->export('view=flat&sort=duration&dir=asc', static fn(): null => null)['names'];
        // The first sort values are read after the files are chosen, which is when this runs.
        $purge = new \SQLite3($this->root . '/db/tabularr.db');
        $purge->busyTimeout(2000);
        $this->db->setAuthorizer(static function (int $action, ?string $name) use ($purge): int {
            static $done = false;
            if (!$done && $action === \SQLite3::INSERT && $name === 'tbr_row_list_keys') {
                $done = true;
                $purge->exec('DELETE FROM media_files WHERE id IN (7, 8)');
            }

            return \SQLite3::OK;
        });
        $during = $this->export('view=flat&sort=duration&dir=asc', static fn(): null => null);
        $this->db->setAuthorizer(null);
        $purge->close();

        self::assertSame(array_values(array_diff($expected, ['file 00007.mkv', 'file 00008.mkv'])), $during['names']);
        self::assertEquals(new ViewExportCounts(self::FILES - 2, 2), $during['counts']);
    }

    /** The list is a table of the connection, which outlives the run. */
    public function testARunLeavesNoListBehind(): void
    {
        foreach ([['view=flat&sort=filename', false], ['view=flat&sort=filename', true], ['view=flat&sort=duration', false], ['view=flat&sort=duration', true]] as [$view, $goOn]) {
            $stream = fopen('php://memory', 'w+b');
            self::assertIsResource($stream);
            $result = $this->rows()->write($view, new CsvWriter($stream), static fn(): bool => $goOn);
            self::assertSame($goOn, $result->isSuccess());
            self::assertSame($goOn ? ViewExportCounts::class : null, $goOn ? $result->getValue()::class : null);
            self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE name LIKE '%row_list%'"));
        }
    }

    /**
     * The filenames the export wrote, in its order, and what it counted. `$afterBlock` hears the
     * rows written after each block.
     *
     * @param \Closure(int): mixed $afterBlock
     * @return array{names: list<string>, counts: ViewExportCounts}
     */
    private function export(string $view, \Closure $afterBlock): array
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $csv = new CsvWriter($stream);
        $result = $this->rows()->write($view . '&filter_preset_id=__none__&column_preset_id=__none__', $csv, static function (int $done, int $total) use ($afterBlock): bool {
            $afterBlock($done);

            return true;
        });
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($csv->finish()->isSuccess());
        rewind($stream);
        $header = fgetcsv($stream, null, ',', '"', '');
        self::assertIsArray($header);
        $column = array_search('Filename', array_map(static fn(mixed $label): string => trim(Cast::toString($label), CsvWriter::BYTE_ORDER_MARK), $header), true);
        self::assertIsInt($column);
        $names = [];
        while (is_array($row = fgetcsv($stream, null, ',', '"', ''))) {
            $names[] = Cast::toString($row[$column] ?? '');
        }
        fclose($stream);

        return ['names' => $names, 'counts' => $result->getValue()];
    }

    /**
     * The filenames the table shows for the view, page by page.
     *
     * @return list<string>
     */
    private function shown(string $view): array
    {
        $service = $this->container->get(MediaTableService::class);
        self::assertInstanceOf(MediaTableService::class, $service);
        parse_str($view . '&filter_preset_id=__none__&column_preset_id=__none__', $parsed);
        $query = [];
        foreach ($parsed as $key => $value) {
            $query[(string) $key] = $value;
        }
        $names = [];
        for ($page = 1; ; $page++) {
            $state = MediaQueryState::fromRequest(new Request('GET', '/ui/media/rows', $query));
            $state->page = $page;
            $state->perPage = 500;
            $result = $service->fetchRows($state);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $payload = $result->getValue();
            self::assertIsArray($payload);
            $rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['filename'])) {
                    $names[] = Cast::toString($row['filename']);
                }
            }
            if (!is_array($payload['meta'] ?? null) || $page >= Cast::toInt($payload['meta']['total_pages'] ?? 0)) {
                return $names;
            }
        }
    }

    private function rows(): MediaViewRows
    {
        $rows = $this->container->get(MediaViewRows::class);
        self::assertInstanceOf(MediaViewRows::class, $rows);

        return $rows;
    }

    private static function path(int $number): string
    {
        return sprintf('/media/Show %02d/file %05d.mkv', intdiv($number, 100) + 1, $number);
    }

    private function addFile(string $path, int $size): void
    {
        self::insertWith($this->db, $path, $size);
    }

    private static function insertWith(\SQLite3|SqliteConnection $db, string $path, int $size): void
    {
        $inserted = $db->exec(sprintf(
            "INSERT INTO media_files (filename, file_path, file_size, file_extension, file_mtime, created_at) VALUES ('%s', '%s', %d, 'mkv', 0, '2026-01-01 00:00:00')",
            basename($path),
            $path,
            $size,
        ));
        self::assertNotFalse($inserted, $db->lastErrorMsg());
    }
}
