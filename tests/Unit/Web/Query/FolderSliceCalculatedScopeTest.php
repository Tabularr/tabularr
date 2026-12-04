<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a `calc_volume.*` value in a folder slice is aggregated over.
 *
 * {@see MediaTableQueryBuilder::canUseFolderSliceCalculatedProjection()} chooses between
 * two ways of producing the same number: a whole-library `GROUP BY media_volume_id`
 * rollup joined into the slice, or the same rollup over the volumes the slice's files are
 * in. The second is the one that keeps folder view usable. The first re-derives 137K files
 * for every one of the ~17 slices a page issues. But it is only a legitimate substitution
 * if both agree on the answer, and "the fast one is also right" is the assumption most
 * worth pinning here.
 *
 * The trap it guards is a projection scoped to the page rather than to the volume. That
 * distinction is invisible whenever a page holds one volume, which is what a hand-made fixture
 * tends to look like, so this one puts two volumes with very different averages in a single
 * directory. A page-scoped aggregate would hand both rows the blended 550, and only a
 * volume-scoped one returns 100 and 1000.
 *
 * Verified against production as well. The first folder page of a large live
 * library, 17 slices under two different sort keys, returns byte-identical rows either
 * way (382 rows, md5 3bf7811d981294f45fd5e509a3e9ecae) while falling from 26.63 s to
 * 0.02 s. This test is the part of that proof that survives without the 5.9 GB database.
 */
final class FolderSliceCalculatedScopeTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $ddl = new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class));
        (new CurrentSchema($mainDatabase, $ddl))->create();

        $now = '2026-08-14 00:00:00';
        $dir = '/media/tv/Show';

        $this->db->exec(
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             VALUES (100, 'Show', '{$dir}', 'series', '{$now}', '{$now}')",
        );

        // Volume 50 averages 100 bytes, volume 51 averages 1000. And both live in the
        // same directory, so one slice returns rows from both.
        $sizes = [50 => [50, 100, 150], 51 => [500, 1000, 1500]];
        $id = 0;
        foreach ($sizes as $volumeId => $fileSizes) {
            $this->db->exec(
                "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at)
                 VALUES ({$volumeId}, 100, {$volumeId}, '{$now}', '{$now}')",
            );
            foreach ($fileSizes as $size) {
                $id++;
                $name = sprintf('v%d-e%02d.mkv', $volumeId, $id);
                $this->db->exec(
                    "INSERT INTO media_items (id, media_title_id, created_at, updated_at)
                     VALUES ({$id}, 100, '{$now}', '{$now}')",
                );
                $this->db->exec(
                    "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at)
                     VALUES ({$id}, {$volumeId}, 100, {$id}, '{$now}', '{$now}')",
                );
                $this->db->exec(
                    "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
                     VALUES ({$id}, {$id}, 100, 1, '{$now}')",
                );
                // `directory` is a generated column derived from file_path/filename.
                $this->db->exec(
                    "INSERT INTO media_files
                        (id, library_id, media_item_id, file_path, filename,
                         file_extension, file_size, file_mtime, created_at, deleted_at)
                     VALUES
                        ({$id}, 10, {$id}, '{$dir}/{$name}', '{$name}',
                         'mkv', {$size}, 1700000000, '{$now}', NULL)",
                );
            }
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function makeState(string $sort): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = $sort;
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'folder';
        $state->path = '';
        $state->activeLibraryIds = [10];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'virtual';
        $state->filterRules = [];
        $state->directChildrenOnly = false;

        return $state;
    }

    /**
     * @return array<string, float> filename => the calculated average it was given
     */
    private function runSlice(string $sort): array
    {
        $query = (new MediaTableQueryBuilder())
            ->buildFolderSliceQuery($this->makeState($sort), ['file.filename', 'calc_volume.avg_file_size'])
            ->forDirectory('/media/tv/Show', 0, 100);

        $stmt = $this->db->prepare($query->sql);
        self::assertNotFalse($stmt, 'slice query failed to prepare: ' . $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);

        $averages = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $averages[RowCast::string($row['col_file_filename'] ?? null)]
                = RowCast::float($row['col_calc_volume_avg_file_size'] ?? null);
        }

        return $averages;
    }

    /**
     * The blended average of all six files is 550. Every row must instead carry its own
     * volume's average, whichever column the page happens to be sorted by.
     *
     * @return array<string, array{0: string}>
     */
    public static function sortKeys(): array
    {
        return [
            'allowlisted sort'      => ['filename'],
            'calculated sort'       => ['calc_volume.avg_file_size'],
            'unlisted joined sort'  => ['entry.release_date'],
        ];
    }

    #[DataProvider('sortKeys')]
    public function testEachRowGetsItsOwnVolumeAverageNotThePageAverage(string $sort): void
    {
        $averages = $this->runSlice($sort);

        self::assertCount(6, $averages, 'All six files in the directory should come back.');

        foreach ($averages as $filename => $average) {
            $expected = str_starts_with($filename, 'v50-') ? 100.0 : 1000.0;
            self::assertSame(
                $expected,
                $average,
                "{$filename} must be averaged over its own volume, not the page (550) or the library.",
            );
        }
    }

    /**
     * The reason the sort key mattered at all: it used to pick the *mechanism*. Both
     * mechanisms must agree, so the numbers cannot depend on which one ran.
     *
     * Keyed by filename and compared order-insensitively on purpose. The two runs are
     * ordered by different columns, and that difference is the point of the sort, not a
     * defect.
     */
    public function testTheSortKeyDoesNotChangeTheNumbers(): void
    {
        $byFilename = $this->runSlice('filename');
        $byCalculated = $this->runSlice('calc_volume.avg_file_size');
        ksort($byFilename);
        ksort($byCalculated);

        self::assertSame(
            $byFilename,
            $byCalculated,
            'Switching sort key switched the projection strategy; it must not switch the values.',
        );
    }
}
