<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Core\Utils\RowCast;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\PathsGoneFromTheDisk;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * A new file of a place continues the oldest line there whose file is gone, and the read that finds
 * it stops at that line rather than reading every version the place holds, so a new version of an
 * episode with thousands of copies costs what the versions before the free line cost.
 *
 * The files of the copies live behind a stream of the test's own, which counts each time the read
 * asks the disk whether a file is there. A random property run then compares every answer with the
 * read before, which asked about every version: the lines in id order, the first one with no live
 * media file on the disk.
 *
 * While a library scan runs, the count of each line's live files and the paths the scan found gone
 * answer instead of the disk, so a copy of a place whose every line holds a live file asks the disk
 * about nothing, and every answer is still the read before's.
 */
final class NewVersionStopsAtTheFirstFreeLineTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    private const string NOW = '2026-12-21 10:00:00';

    private int $titleId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        CountedFiles::register();
    }

    protected function tearDown(): void
    {
        CountedFiles::unregister();
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testANewVersionContinuesTheOldestFreeLineWithoutAskingAboutTheCopiesAfterIt(): void
    {
        $this->bootTheApp('first-free-line');
        $entry = $this->episode();
        $free = $this->line([$entry], 'gone');
        for ($copy = 1; $copy <= 50; $copy++) {
            $this->line([$entry], 'on disk');
        }
        CountedFiles::$asked = 0;

        $line = $this->lineOfANewFile(FilePlace::entries($this->titleId, [$entry]));

        self::assertSame($free, $line, 'The new file continues the line whose file is gone.');
        self::assertSame(0, CountedFiles::$asked, 'No copy after the free line is asked about.');
    }

    public function testANewVersionAsksAboutEachCopyBeforeTheFreeLineOnce(): void
    {
        $this->bootTheApp('first-free-line-last');
        $entry = $this->episode();
        for ($copy = 1; $copy <= 20; $copy++) {
            $this->line([$entry], 'on disk');
        }
        $free = $this->line([$entry], 'live but gone from the disk');
        $this->line([$entry], 'on disk');
        CountedFiles::$asked = 0;

        $line = $this->lineOfANewFile(FilePlace::entries($this->titleId, [$entry]));

        self::assertSame($free, $line, 'A live row whose file is gone from the disk frees its line.');
        self::assertSame(21, CountedFiles::$asked);
    }

    /**
     * Places of an episode, two episodes in one file, a film, and an extra, each with lines of every
     * kind in a random order, answer what the read before answered.
     */
    public function testEveryAnswerIsTheAnswerOfTheReadBefore(): void
    {
        $this->bootTheApp('first-free-line-property');
        mt_srand(854);
        $first = $this->episode();
        $second = $this->episode(2);
        $kinds = ['gone', 'on disk', 'live but gone from the disk', 'on disk and gone', 'no file'];
        for ($round = 0; $round < 40; $round++) {
            $this->exec('SAVEPOINT round');
            $places = [
                'episode' => [FilePlace::entries($this->titleId, [$first]), [$first]],
                'two episodes' => [FilePlace::entries($this->titleId, [$first, $second]), [$first, $second]],
                'the two the other way' => [FilePlace::entries($this->titleId, [$second, $first]), [$second, $first]],
                'film' => [FilePlace::film($this->titleId), []],
                'extra' => [FilePlace::extra($this->titleId, 'trailer'), null],
            ];
            for ($line = 0, $lines = mt_rand(0, 12); $line < $lines; $line++) {
                $links = [[$first], [$first, $second], [$second, $first], [], null][mt_rand(0, 4)];
                $this->line($links, $kinds[mt_rand(0, count($kinds) - 1)]);
            }
            foreach ($places as $name => [$place, $links]) {
                self::assertSame($this->readBefore($links), $this->lineOfANewFile($place), "Round $round, $name.");
            }
            $this->exec('ROLLBACK TO round');
            $this->exec('RELEASE round');
        }
    }

    public function testWhileAScanRunsACopyOfAPlaceWhoseEveryLineHoldsALiveFileAsksTheDiskNothing(): void
    {
        $this->bootTheApp('copies-while-a-scan-runs');
        $entry = $this->episode();
        for ($copy = 1; $copy <= 50; $copy++) {
            $this->line([$entry], 'on disk');
        }
        $this->service(PathsGoneFromTheDisk::class)->begin();
        CountedFiles::$asked = 0;

        $line = $this->lineOfANewFile(FilePlace::entries($this->titleId, [$entry]));

        self::assertNull($line, 'The copy starts a line of its own.');
        self::assertSame(0, CountedFiles::$asked, 'No copy is asked about.');
    }

    public function testWhileAScanRunsTheOldestLineOfAFileItFoundGoneIsFree(): void
    {
        $this->bootTheApp('gone-while-a-scan-runs');
        $entry = $this->episode();
        for ($copy = 1; $copy <= 20; $copy++) {
            $this->line([$entry], 'on disk');
        }
        $free = $this->line([$entry], 'live but gone from the disk');
        $this->line([$entry], 'live but gone from the disk');
        $this->line([$entry], 'on disk');
        $gone = $this->service(PathsGoneFromTheDisk::class);
        $gone->begin();
        $gone->add([CountedFiles::PREFIX . $free . '.mkv', CountedFiles::PREFIX . ($free + 1) . '.mkv']);
        CountedFiles::$asked = 0;

        $line = $this->lineOfANewFile(FilePlace::entries($this->titleId, [$entry]));

        self::assertSame($free, $line, 'The line of the oldest file the scan found gone is free.');
        self::assertSame(1, CountedFiles::$asked, 'Only the file of that line, which the walk did not list, is asked about.');
    }

    /**
     * While a scan runs that found every live file gone that is gone from the disk, and that did not
     * list some files that are still on the disk, as a file outside the libraries, every place of the
     * random rounds answers what the read before answered, and asks the disk about no file but those
     * the walk did not list.
     */
    public function testWhileAScanRunsEveryAnswerIsTheAnswerOfTheReadBefore(): void
    {
        $this->bootTheApp('first-free-line-property-scan');
        mt_srand(860);
        $first = $this->episode();
        $second = $this->episode(2);
        $kinds = ['gone', 'on disk', 'live but gone from the disk', 'on disk and gone', 'no file', 'on disk but not walked'];
        $gone = $this->service(PathsGoneFromTheDisk::class);
        for ($round = 0; $round < 40; $round++) {
            $this->exec('SAVEPOINT round');
            // The ids of a round's lines come again in the next, so the files on the disk start empty.
            CountedFiles::register();
            $gone->begin();
            $places = [
                'episode' => [FilePlace::entries($this->titleId, [$first]), [$first]],
                'two episodes' => [FilePlace::entries($this->titleId, [$first, $second]), [$first, $second]],
                'the two the other way' => [FilePlace::entries($this->titleId, [$second, $first]), [$second, $first]],
                'film' => [FilePlace::film($this->titleId), []],
                'extra' => [FilePlace::extra($this->titleId, 'trailer'), null],
            ];
            for ($line = 0, $lines = mt_rand(0, 12); $line < $lines; $line++) {
                $links = [[$first], [$first, $second], [$second, $first], [], null][mt_rand(0, 4)];
                $kind = $kinds[mt_rand(0, count($kinds) - 1)];
                $made = $this->line($links, $kind === 'on disk but not walked' ? 'on disk' : $kind);
                if ($kind === 'live but gone from the disk' || $kind === 'on disk but not walked') {
                    $gone->add([CountedFiles::PREFIX . $made . '.mkv']);
                }
            }
            $notListed = count($gone->pathsFrom(0));
            foreach ($places as $name => [$place, $links]) {
                $expected = $this->readBefore($links);
                CountedFiles::$asked = 0;
                self::assertSame($expected, $this->lineOfANewFile($place), "Round $round, $name.");
                self::assertLessThanOrEqual($notListed, CountedFiles::$asked, "Round $round, $name asks the disk only about the files the walk did not list.");
            }
            $gone->end();
            $this->exec('ROLLBACK TO round');
            $this->exec('RELEASE round');
        }
    }

    /**
     * A scan that finds files gone piece by piece is answered for each piece, and the record gives a
     * reader the paths it added since the last read, each once, so the lines of a scan's gone files
     * are read once however many pieces it walks.
     */
    public function testAScanThatFindsFilesGoneInPiecesFreesTheLineOfEachPiece(): void
    {
        $this->bootTheApp('gone-in-pieces');
        $entry = $this->episode();
        $first = $this->line([$entry], 'live but gone from the disk');
        $second = $this->line([$entry], 'live but gone from the disk');
        $gone = $this->service(PathsGoneFromTheDisk::class);
        $gone->begin();
        $gone->add([CountedFiles::PREFIX . $second . '.mkv']);

        self::assertSame($second, $this->lineOfANewFile(FilePlace::entries($this->titleId, [$entry])), 'The first piece frees the second line.');
        self::assertSame([CountedFiles::PREFIX . $second . '.mkv'], $gone->pathsFrom(0));

        $gone->add([CountedFiles::PREFIX . $first . '.mkv', CountedFiles::PREFIX . $second . '.mkv']);

        self::assertSame([CountedFiles::PREFIX . $first . '.mkv'], $gone->pathsFrom(1), 'A path added again is not read again.');
        self::assertSame($first, $this->lineOfANewFile(FilePlace::entries($this->titleId, [$entry])), 'The next piece frees the older line.');
        $gone->end();
        $gone->begin();
        self::assertSame([], $gone->pathsFrom(0), 'A new scan starts an empty record.');
    }

    /** The line `lineOf()` gives a new file at `$place`, or null where it starts a new line, which is rolled back. */
    private function lineOfANewFile(FilePlace $place): ?int
    {
        $before = RowCast::int($this->appDb()->querySingle('SELECT COALESCE(MAX(id), 0) FROM media_items'));
        $this->exec('SAVEPOINT ask');
        $line = $this->service(MediaIdentityRepository::class)->lineOf($place, self::NOW);
        $this->exec('ROLLBACK TO ask');
        $this->exec('RELEASE ask');
        self::assertTrue($line->isSuccess(), $line->getMessage());

        return $line->getValue() > $before ? null : $line->getValue();
    }

    /**
     * The read before: every line of the place in id order, and the first with no live media file on
     * the disk.
     *
     * @param list<int>|null $links The episodes of an episode place in order, none for a film, or null for the extra.
     */
    private function readBefore(?array $links): ?int
    {
        $lines = $links === null
            ? $this->ids("SELECT mi.id FROM media_items mi JOIN media_title_extras e ON e.id = mi.media_title_extra_id WHERE e.media_title_id = {$this->titleId} AND e.extra_key = 'trailer' ORDER BY mi.id")
            : array_values(array_filter(
                $this->ids("SELECT id FROM media_items WHERE media_title_id = {$this->titleId} AND part_number = 1 AND kind = 'media' ORDER BY id"),
                fn(int $id): bool => $this->ids("SELECT media_entry_id FROM media_entry_items WHERE media_item_id = $id ORDER BY position") === $links,
            ));
        foreach ($lines as $id) {
            $there = false;
            foreach ($this->texts("SELECT file_path FROM media_files WHERE media_item_id = $id AND deleted_at IS NULL") as $path) {
                $there = $there || file_exists($path);
            }
            if (!$there) {
                return $id;
            }
        }

        return null;
    }

    private function episode(int $number = 1): int
    {
        if ($this->titleId === 0) {
            $this->exec("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES ('Copies', '/m/Copies', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->titleId = RowCast::int($this->appDb()->lastInsertRowID());
            $this->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$this->titleId}, 1, '" . self::NOW . "', '" . self::NOW . "')");
        }
        $volume = RowCast::int($this->appDb()->querySingle("SELECT id FROM media_volumes WHERE media_title_id = {$this->titleId}"));
        $this->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($volume, {$this->titleId}, $number, '" . self::NOW . "', '" . self::NOW . "')");

        return RowCast::int($this->appDb()->lastInsertRowID());
    }

    /**
     * A line of the title linked to `$links` in their order, none for a film, or of the extra for
     * null, holding a file of the kind `$file` names.
     *
     * @param list<int>|null $links
     */
    private function line(?array $links, string $file): int
    {
        $place = match (true) {
            $links === null => FilePlace::extra($this->titleId, 'trailer'),
            $links === [] => FilePlace::film($this->titleId),
            default => FilePlace::entries($this->titleId, $links),
        };
        $made = $this->service(MediaIdentityRepository::class)->lineOf($place, self::NOW, startsLine: true);
        self::assertTrue($made->isSuccess(), $made->getMessage());
        $line = $made->getValue();
        $path = CountedFiles::PREFIX . $line . '.mkv';
        if ($file === 'gone' || $file === 'on disk and gone') {
            $this->file($line, $path, deleted: true);
        }
        if ($file === 'on disk') {
            $this->file($line, CountedFiles::there($path));
        }
        if ($file === 'live but gone from the disk') {
            $this->file($line, $path);
        }
        if ($file === 'on disk and gone') {
            $this->file($line, CountedFiles::there(CountedFiles::PREFIX . $line . '-b.mkv'));
        }

        return $line;
    }

    private function file(int $line, string $path, bool $deleted = false): void
    {
        $this->exec(sprintf(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES (%d, '%s', '%s', 'mkv', 1000, 1, '%s', %s, %s)",
            $line,
            $path,
            basename($path),
            self::NOW,
            $deleted ? "'" . self::NOW . "'" : 'NULL',
            $deleted ? "'missing'" : 'NULL',
        ));
    }

    /** @return list<int> */
    private function ids(string $sql): array
    {
        return array_map(RowCast::int(...), $this->texts($sql));
    }

    /** @return list<string> */
    private function texts(string $sql): array
    {
        $rows = $this->appDb()->query($sql);
        self::assertNotFalse($rows, $this->appDb()->lastErrorMsg());
        $values = [];
        while (is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
            $values[] = RowCast::string($row[0]);
        }

        return $values;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->appDb()->exec($sql), $this->appDb()->lastErrorMsg() . ' in ' . $sql);
    }
}

/**
 * A stream of files that exist only in memory, which counts how often a file of it is asked about.
 */
final class CountedFiles
{
    public const string PREFIX = 'counted://copies/';

    public static int $asked = 0;

    /** @var array<string, true> */
    private static array $there = [];

    /** @var resource|null */
    public $context;

    public static function register(): void
    {
        self::$there = [];
        self::$asked = 0;
        if (!in_array('counted', stream_get_wrappers(), true)) {
            stream_wrapper_register('counted', self::class);
        }
    }

    public static function unregister(): void
    {
        if (in_array('counted', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('counted');
        }
    }

    public static function there(string $path): string
    {
        self::$there[$path] = true;

        return $path;
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        self::$asked++;

        return isset(self::$there[$path]) ? ['mode' => 0100644, 'size' => 1000] : false;
    }
}
