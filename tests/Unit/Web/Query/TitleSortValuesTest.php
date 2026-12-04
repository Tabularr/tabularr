<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Query\PreparedSortFiles;
use App\Web\Query\TitleColumnValues;
use App\Web\Query\TitleSortValues;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\TemporaryDirectory;
use Tests\Support\Web\SeedsMediaTableRows;

/** Pins how a slow sort of the Posters view is read: in steps, one at a time, ended, and held for a while. */
final class TitleSortValuesTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    private const string COLUMN = 'general.format';

    private string $folder;
    private TitleSortValues $values;
    private PreparedSortFiles $files;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        foreach ([1 => 'MKV', 2 => 'MP4', 3 => ''] as $id => $format) {
            $this->seedTitle($id, 'Title ' . $id, '/m/' . $id, ['kind' => 'movie']);
            $this->seedFile($id, $id, '/m/' . $id . '/x.mkv');
            if ($format !== '') {
                $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format) VALUES ({$id}, 1, 1, '{$format}')");
            }
        }
        $this->folder = TemporaryDirectory::create('title-sorts') . '/sorts';
        $this->values = $this->valuesIn($this->folder);
    }

    /** A column that is not slow is read by the request that sorts by it. */
    public function testOnlyASlowColumnIsPrepared(): void
    {
        self::assertTrue($this->values->hasToBePrepared(self::COLUMN, false));
        foreach (['file.filename', 'title.release_year', 'audio.format', 'calc_title.file_count'] as $quick) {
            self::assertFalse($this->values->hasToBePrepared($quick, false), $quick);
        }
        self::assertFalse(TitleColumnValues::isSlow('file.file_size'));
    }

    /** The values are held after they are read, for this worker and every other. */
    public function testThePreparedValuesServeEveryWorker(): void
    {
        self::assertSame('ready', $this->successValue($this->values->prepare(self::COLUMN, 'ticket')));

        $other = $this->valuesIn($this->folder);
        self::assertFalse($other->hasToBePrepared(self::COLUMN, false));
        self::assertSame([1 => 'MKV', 2 => 'MP4'], $this->copied($other));
    }

    /**
     * The values come with the change counts their steps were read at, which every worker that
     * fills a set from them keeps the set on, and those counts are the ones before a later write.
     */
    public function testThePreparedValuesCarryTheCountsTheyWereReadAt(): void
    {
        $counts = (new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger)))->changeCounts();
        self::assertNotNull($counts);
        self::assertSame('ready', $this->successValue($this->values->prepare(self::COLUMN, 'ticket')));
        $this->exec("UPDATE mediainfo_general_tracks SET format = 'AVI' WHERE media_file_id = 1");

        $this->exec('CREATE TEMP TABLE held (id INTEGER PRIMARY KEY, v)');
        $watched = $this->successValue($this->valuesIn($this->folder)->copyTo('held', self::COLUMN));
        self::assertArrayHasKey('main.mediainfo_general_tracks', $watched);
        self::assertArrayHasKey('main.media_files', $watched);
        foreach ($watched as $table => $count) {
            self::assertSame($counts[$table]['count'] ?? null, $count, $table);
        }
    }

    /** A text that no JSON escape is needed for, and one it is, come out as they went in. */
    public function testTheValuesAreHeldAsTheyAre(): void
    {
        $this->exec("UPDATE mediainfo_general_tracks SET format = 'a \"quoted\" \\ text — ü' || char(9) || 'b' WHERE media_file_id = 1");
        $this->successValue($this->values->prepare(self::COLUMN, 'ticket'));

        self::assertSame("a \"quoted\" \\ text — ü\tb", $this->copied($this->values)[1]);
    }

    /** One sort is read at a time, and the one that has to wait is told so. */
    public function testOneSortIsReadAtATime(): void
    {
        mkdir($this->folder);
        $lane = fopen($this->folder . '/lane.lock', 'c');
        self::assertNotFalse($lane);
        self::assertTrue(flock($lane, LOCK_EX | LOCK_NB));
        self::assertSame('busy', $this->successValue($this->values->prepare(self::COLUMN, 'ticket')));
        self::assertTrue($this->values->hasToBePrepared(self::COLUMN, false));

        flock($lane, LOCK_UN);
        fclose($lane);
        self::assertSame('ready', $this->successValue($this->values->prepare(self::COLUMN, 'ticket')));
    }

    /** A sort the page ended writes nothing, and its mark is gone afterwards. */
    public function testAnEndedSortWritesNothing(): void
    {
        $this->files->end('ticket');
        self::assertSame('ended', $this->successValue($this->values->prepare(self::COLUMN, 'ticket')));
        self::assertTrue($this->values->hasToBePrepared(self::COLUMN, false));

        self::assertSame('ready', $this->successValue($this->values->prepare(self::COLUMN, 'ticket')), 'The next sort of the same page.');
        $this->files->end('another');
        self::assertSame('ready', $this->successValue($this->values->prepare('general.format_version', 'ticket')), 'Another page ended its own.');
    }

    /** A new sort waits for values as old as a change to the files, and a view already open does not. */
    public function testValuesAreReadAgainAfterAChangeToTheFiles(): void
    {
        $this->successValue($this->values->prepare(self::COLUMN, 'ticket'));
        $this->seedFile(9, 3, '/m/3/y.mkv');

        self::assertTrue($this->values->hasToBePrepared(self::COLUMN, false));
        self::assertFalse($this->values->hasToBePrepared(self::COLUMN, true));
    }

    /** Values grow old for a new sort, and later for an open view too, and then the file goes. */
    public function testValuesGrowOld(): void
    {
        $this->successValue($this->values->prepare(self::COLUMN, 'ticket'));
        $file = (glob($this->folder . '/*.sort') ?: [''])[0];

        touch($file, time() - SettingsRegistry::TITLE_SET_STAMP_SECONDS - 5);
        self::assertTrue($this->values->hasToBePrepared(self::COLUMN, false));
        self::assertFalse($this->values->hasToBePrepared(self::COLUMN, true));

        touch($file, time() - SettingsRegistry::TITLE_VALUES_KEPT_SECONDS - 5);
        self::assertTrue($this->values->hasToBePrepared(self::COLUMN, true));
        $this->successValue($this->values->prepare('general.format_version', 'ticket'));
        self::assertFileDoesNotExist($file);
    }

    /** A file cut short holds nothing. */
    public function testAFileCutShortHoldsNothing(): void
    {
        $this->successValue($this->values->prepare(self::COLUMN, 'ticket'));
        $file = (glob($this->folder . '/*.sort') ?: [''])[0];
        $text = (string) file_get_contents($file);
        file_put_contents($file, substr($text, 0, (int) strrpos($text, "\n")));

        $this->exec('CREATE TEMP TABLE held (id INTEGER PRIMARY KEY, v)');
        self::assertTrue($this->values->copyTo('held', self::COLUMN)->isFailure());
    }

    private function valuesIn(string $folder): TitleSortValues
    {
        $this->files = new PreparedSortFiles($folder, $this->logger, new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory), self::createStub(MonotonicClock::class));

        return new TitleSortValues($this->files, new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger)), $this->main, $this->factory, $this->logger);
    }

    /** @return array<int, string> */
    private function copied(TitleSortValues $values): array
    {
        $this->exec('CREATE TEMP TABLE held (id INTEGER PRIMARY KEY, v)');
        $this->successValue($values->copyTo('held', self::COLUMN));
        $copied = [];
        foreach ($this->rows('SELECT id, v FROM held ORDER BY id') as $row) {
            $copied[RowCast::int($row['id'] ?? null)] = RowCast::string($row['v'] ?? null);
        }

        return $copied;
    }
}
