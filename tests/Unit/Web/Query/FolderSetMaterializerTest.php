<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\PreparedSortFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\TemporaryDirectory;
use Tests\Support\Web\SeedsMediaTableRows;
use Tests\Support\Web\SharedQuerySetsFixture;

/** Pins the order of Folder view's folders by a column, where each one's header stands, and when the order is read again. */
final class FolderSetMaterializerTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    private FolderSetMaterializer $sets;
    private string $sortsFolder;
    private float $now = 1000.0;

    /** The Unix time the materializer reads a filter's dates from now at, which only a case moves. */
    private int $wallNow = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies')");
        // Two formats that agree, one that differs, one subtitle beside a film, and a folder with no track.
        foreach (['/m/Beta/a.mkv' => 'AAC', '/m/Beta/b.mkv' => 'AAC', '/m/alpha/c.mkv' => 'DTS', '/m/alpha/d.mkv' => 'AC-3', '/m/Gamma/e.mkv' => 'FLAC', '/m/Gamma/e.srt' => '', '/m/empty/f.mkv' => '', '/m/Delta/g.mkv' => 'DTS'] as $path => $format) {
            $id = (int) $this->db->querySingle('SELECT COALESCE(MAX(id), 0) + 1 FROM media_files');
            $this->insert('media_files', ['id' => $id, 'file_path' => $path, 'filename' => basename($path), 'file_extension' => pathinfo($path, PATHINFO_EXTENSION), 'file_size' => 10 * $id, 'file_mtime' => 1000 - $id, 'created_at' => '2026-01-01', 'library_id' => 1]);
            if ($format !== '') {
                $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, channels) VALUES ({$id}, 1, 0, '{$format}', {$id})");
            }
        }
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(fn(): float => $this->now);
        $stamps = new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory);
        $results = new ResultHandler($this->logger);
        $this->sets = new FolderSetMaterializer(
            $clock,
            $this->main,
            $this->factory,
            $this->logger,
            $results,
            new MediaTableQueryBuilder(),
            new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results),
            $stamps,
            new PreparedSortFiles($this->sortsFolder = TemporaryDirectory::create('folder-sorts'), $this->logger, $stamps, $clock),
            SharedQuerySetsFixture::store($this->main, $this->logger, null, $clock),
            fn(): int => $this->wallNow,
        );
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function orders(): iterable
    {
        yield 'a shared value, the mixed and the empty last' => ['audio.format', 'asc', ['Beta', 'Delta', 'Gamma', 'alpha', 'empty']];
        yield 'and last the other way' => ['audio.format', 'desc', ['Gamma', 'Delta', 'Beta', 'alpha', 'empty']];
        yield 'the total size' => ['file.file_size', 'desc', ['Gamma', 'Delta', 'alpha', 'empty', 'Beta']];
        yield 'the newest date' => ['file.file_mtime', 'desc', ['Beta', 'alpha', 'Gamma', 'empty', 'Delta']];
        yield 'a slow column' => ['calc_audio.max_channels', 'asc', ['Gamma', 'Delta', 'alpha', 'Beta', 'empty']];
    }

    /** @param list<string> $expected */
    #[DataProvider('orders')]
    public function testFoldersStandInTheOrderOfTheirValues(string $column, string $direction, array $expected): void
    {
        self::assertSame($expected, $this->folders($this->state($column, $direction)));
        self::assertCount($column === 'file.file_size' ? 0 : 1, glob($this->sortsFolder . '/*.sort') ?: []);
    }

    /** Each folder's header stands after the headers and files of the folders before it. */
    public function testAWindowHoldsTheFoldersThatReachIntoIt(): void
    {
        $this->folders($this->state('audio.format', 'asc'));
        self::assertSame(['folders' => 5, 'files' => 8], $this->sets->totals());

        $at = fn(int $offset, int $end): array => array_map(static fn(array $group): string => basename($group['label']) . ' ' . $group['pos'] . ' ' . $group['count'], $this->successValue($this->sets->window($offset, $end)));
        self::assertSame(['Beta 0 2', 'Delta 3 1'], $at(0, 4));
        self::assertSame(['Beta 0 2', 'Delta 3 1', 'Gamma 5 2'], $at(2, 6));
        self::assertSame(['Gamma 5 2', 'alpha 8 2'], $at(7, 11));
        self::assertSame(['empty 11 1'], $at(12, 13));
    }

    /** The files a filter leaves are the files whose value counts, and the ones that take a place. */
    public function testAFilterThatHidesHalfAFolderChangesItsValue(): void
    {
        $state = $this->state('audio.format', 'asc');
        $state->filterRules = [['source' => 'file', 'field' => 'file_size', 'operator' => 'eq', 'values' => ['30', '80']]];

        self::assertSame(['alpha', 'Delta'], $this->folders($state), 'The other file of alpha is hidden, so its format is the one shown.');
        self::assertSame(['folders' => 2, 'files' => 2], $this->sets->totals());
    }

    /** The other direction orders the kept values again and reads none. */
    public function testTheOtherDirectionReadsNoValueAgain(): void
    {
        $this->folders($this->state('audio.format', 'asc'));
        $this->exec("UPDATE temp.tbr_folders_values SET v = 'Z' WHERE d = '/m/empty'");
        $this->touchMarks('audio.format');

        self::assertSame('empty', $this->folders($this->state('audio.format', 'desc'))[0]);
        self::assertSame(['Gamma', 'Delta', 'alpha', 'empty', 'Beta'], $this->folders($this->state('file.file_size', 'desc')));
        // The order runtime.db stored holds the value written above, which no change count
        // covers, so it goes before this connection's values are read again.
        $this->exec('DELETE FROM runtime.cache_query_sets');
        self::assertSame('Gamma', $this->folders($this->state('audio.format', 'desc'))[0], 'Another column\'s values took their place.');
    }

    /** The order is kept while nothing was written, for blocks of an open view a while longer, and while no file changed. */
    public function testTheOrderIsReadAgainAfterAChange(): void
    {
        $state = $this->state('audio.format', 'asc');
        $this->folders($state);
        self::assertTrue($this->held($state));

        $this->exec("UPDATE media_titles SET title = 'x'");
        self::assertTrue($this->held($state), 'No file changed.');
        $this->insert('media_files', ['id' => 50, 'file_path' => '/m/Beta/new.mkv', 'filename' => 'new.mkv', 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1, 'created_at' => '2026-01-01', 'library_id' => 1]);
        $block = $this->state('audio.format', 'asc');
        $block->knownTotalRows = 13;
        self::assertTrue($this->held($block));
        self::assertFalse($this->held($state));

        $this->folders($state);
        $this->exec("UPDATE media_titles SET title = 'y'");
        $this->exec("INSERT INTO libraries (id, name) VALUES (7, 'x')");
        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS;
        self::assertFalse($this->held($state));
    }

    /**
     * With the writes to the tables its values read counted, the order is kept across a write to
     * a table they did not read for longer than any time limit, and read again after a write to a
     * table they read.
     */
    public function testACountedOrderIsKeptAcrossAWriteToATableItDidNotRead(): void
    {
        foreach (TableChangeCounts::statements(array_intersect_key(TableChangeCounts::MAIN, array_flip(['media_files', 'media_items', 'media_titles', 'media_entries', 'media_entry_items', 'mediainfo_audio_tracks']))) as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, created_at, updated_at) SELECT id, 1, 1, id * 60, 'now', 'now' FROM media_files");
        $state = $this->state('general.duration', 'asc');
        $this->folders($state);

        $this->exec("INSERT INTO libraries (id, name) VALUES (7, 'x')");
        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS + SettingsRegistry::TITLE_SET_BLOCK_SECONDS;
        self::assertTrue($this->held($state), 'No table the values read changed.');

        $this->exec('UPDATE mediainfo_general_tracks SET duration = 1 WHERE media_file_id = 7');
        self::assertFalse($this->held($state));
    }

    /**
     * The order of a slow sort, which a request prepares in steps beforehand, is kept across a
     * write to a table its values did not read for longer than any time limit, and read again
     * after a write to a table they read, as the order of a quick sort is.
     */
    public function testASlowSortsOrderIsKeptAcrossAWriteToATableItDidNotRead(): void
    {
        $state = $this->state('calc_audio.max_channels', 'asc');
        self::assertSame('ready', $this->successValue($this->sets->prepare($state, 'ticket')));
        self::assertSame(['Gamma', 'Delta', 'alpha', 'Beta', 'empty'], $this->folders($state));

        $this->exec("INSERT INTO libraries (id, name) VALUES (7, 'x')");
        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS + SettingsRegistry::TITLE_SET_BLOCK_SECONDS;
        self::assertTrue($this->held($state), 'No table the values read changed.');

        $this->exec('UPDATE mediainfo_audio_tracks SET channels = 99 WHERE media_file_id = 1');
        self::assertFalse($this->held($state));
    }

    /**
     * A filter that names a time by how far it is from now finds other files as time passes
     * while no table changes, so its kept order holds only while that time does, and is read
     * again a second later rather than kept to the end of the hour.
     */
    public function testAnOrderForAFilterOfATimeFromNowIsReadAgainWhenTheTimeMoves(): void
    {
        $state = $this->state('audio.format', 'asc');
        $state->filterRules = [['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['90 minutes ago'], 'connector' => 'and']];
        $this->folders($state);
        self::assertTrue($this->held($state));

        // The clock is the test's, so a second that passes while a loaded machine fills the set
        // moves nothing, and the time moves only here.
        $this->wallNow++;
        self::assertFalse($this->held($state), 'The time the filter names moved on.');
    }

    /** A slow sort is prepared once for both workers, and a filter has values of its own. */
    public function testASlowSortIsPreparedForItsFilter(): void
    {
        $state = $this->state('calc_audio.max_channels', 'asc');
        self::assertTrue($this->sets->hasToBePrepared($state, false));
        self::assertSame('ready', $this->successValue($this->sets->prepare($state, 'ticket')));
        self::assertFalse($this->sets->hasToBePrepared($this->state('calc_audio.max_channels', 'desc'), false));

        $filtered = $this->state('calc_audio.max_channels', 'asc');
        $filtered->q = 'alpha';
        self::assertTrue($this->sets->hasToBePrepared($filtered, true));
        self::assertFalse($this->sets->hasToBePrepared($this->state('file.file_size', 'asc'), false));
    }

    /** The steps of a slow sort read each file once, also the last of a step and the first of the next. */
    public function testTheStepsOfASlowSortReadEachFileOnce(): void
    {
        foreach ([0, 1] as $of) {
            $id = SettingsRegistry::FOLDER_VALUES_STEP + $of;
            $this->insert('media_files', ['id' => $id, 'file_path' => "/m/Step/{$id}.mkv", 'filename' => "{$id}.mkv", 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1, 'created_at' => '2026-01-01', 'library_id' => 1]);
            $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, channels) VALUES ({$id}, 1, 0, 'AAA', 2)");
        }
        self::assertSame('Step', $this->folders($this->state('audio.format', 'asc'))[0]);
        self::assertSame(['folders' => 6, 'files' => 10], $this->sets->totals());
    }

    private function state(string $column, string $direction): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->view = 'folder';
        $state->folderSort = $column;
        $state->folderDirection = $direction;

        return $state;
    }

    private function held(MediaQueryState $state): bool
    {
        $state->folderSetKey = '';

        return $this->sets->find($state);
    }

    /** Takes the connection's marks anew, as a request that filled the set does. */
    private function touchMarks(string $column): void
    {
        $state = $this->state($column, 'asc');
        $this->sets->find($state);
        $this->successValue($this->sets->fill($state));
    }

    /** @return list<string> the folders in order */
    private function folders(MediaQueryState $state): array
    {
        if (!$this->held($state)) {
            $this->successValue($this->sets->fill($state));
        }

        return array_map(static fn(array $group): string => basename($group['label']), $this->successValue($this->sets->window(0, 100)));
    }
}
