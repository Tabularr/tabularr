<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\RunRemovedFileCounts;
use PHPUnit\Framework\TestCase;

/** A run's removed files are counted per folder and per title, and only that run's. */
final class RunRemovedFileCountsTest extends TestCase
{
    private SqliteConnection $db;
    private RunRemovedFileCounts $counts;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $this->counts = new RunRemovedFileCounts($main, $logger, new SqliteRunnerFactory());

        foreach ([1 => '/lib/Show', 2 => '/lib/Film'] as $title => $path) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, title, created_at, updated_at) VALUES ({$title}, '{$path}', 'series', 'T', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$title}, {$title}, 'media', '2026-01-01', '2026-01-01')");
        }
        // Files 1 to 3 are in Season 01 of title 1, file 4 in Season 02, file 5 in title 2, and file 6 in the folder 123.
        foreach ([1 => [1, '/lib/Show/Season 01'], 2 => [1, '/lib/Show/Season 01'], 3 => [1, '/lib/Show/Season 01'], 4 => [1, '/lib/Show/Season 02'], 5 => [2, '/lib/Film'], 6 => [2, '123']] as $id => [$item, $folder]) {
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$item}, '{$folder}/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 0, '2026-01-01')");
        }
        // Run 7 found files 1, 2, 4 and 6 removed and file 3 still here. Run 8 found file 5 removed.
        foreach ([[7, 1, 1], [7, 2, 1], [7, 3, 0], [7, 4, 1], [7, 6, 1], [8, 5, 1]] as [$job, $file, $matched]) {
            $this->exec("INSERT INTO runtime.job_files (job_id, media_file_id, matched) VALUES ({$job}, {$file}, {$matched})");
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachFolderCountsTheRunsRemovedFilesInIt(): void
    {
        $counts = $this->counts->byFolder(7, ['/lib/Show/Season 01', '/lib/Show/Season 02', '/lib/Film', '123', '/lib/Elsewhere'])->getValue();

        self::assertSame(['/lib/Show/Season 01' => 2, '/lib/Show/Season 02' => 1, 123 => 1], $counts);
    }

    public function testEachTitleCountsTheRunsRemovedFilesInIt(): void
    {
        self::assertSame([1 => 3, 2 => 1], $this->counts->byTitle(7, [1, 2])->getValue());
        self::assertSame([2 => 1], $this->counts->byTitle(8, [1, 2])->getValue());
        self::assertSame([], $this->counts->byTitle(9, [1, 2])->getValue());
        self::assertSame([], $this->counts->byTitle(7, [])->getValue());
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
