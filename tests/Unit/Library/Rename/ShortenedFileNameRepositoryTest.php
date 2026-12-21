<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Rename\ShortenedFileNameRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A shortened file is found by the path it has now, and a later shortening of the same path
 * replaces its record. A moved title folder carries the records along through
 * {@see \App\Library\Libraries\Location\MediaLocationMoveRepository::rewrite()}.
 */
final class ShortenedFileNameRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private ShortenedFileNameRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(CurrentSchema::mediaFileShortenedNamesDdl());
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $this->repository = new ShortenedFileNameRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAShortenedFileIsFoundByItsPathAndALaterShorteningReplacesItsRecord(): void
    {
        $short = '/media/Show (2024)/S01/Show - S01E01 - A Lo....mkv';
        self::assertSucceeded($this->repository->record($short, '/media/Show (2024)/S01/Show - S01E01 - A Long Title.mkv', '2026-12-05 10:00:00'));
        self::assertSucceeded($this->repository->record($short, '/media/Show (2024)/S01/Show - S01E01 - A Longer Title.mkv', '2026-12-05 11:00:00'));

        self::assertSame(
            [$short => 'Show - S01E01 - A Longer Title.mkv'],
            self::assertSucceeded($this->repository->shortenedAmong([$short, '/media/Show (2024)/S01/Show - S01E02.mkv'])),
        );
        self::assertSame([], self::assertSucceeded($this->repository->shortenedAmong([])));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_shortened_names'));
    }

    /**
     * A file the task shortens again, after a lower limit or a shorter folder, keeps the name it
     * had before the first cut, and its record moves to the new name rather than staying behind
     * at a path no file has.
     */
    public function testAFileShortenedAgainKeepsItsFirstNameAndLeavesNoRecordBehind(): void
    {
        $long = '/media/Film (2025)/Film The Room in the Tower (2025).mkv';
        $first = '/media/Film (2025)/Film The... (2025).mkv';
        $second = '/media/Film (2025)/Film... (2025).mkv';
        self::assertSucceeded($this->repository->record($first, $long, '2026-12-05 10:00:00'));

        self::assertSucceeded($this->repository->record($second, $first, '2026-12-05 11:00:00'));

        self::assertSame([$second => 'Film The Room in the Tower (2025).mkv'], self::assertSucceeded($this->repository->shortenedAmong([$first, $second])));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_shortened_names'));
    }

    /**
     * An undo that gives a file shortened twice its first shorter name back moves the record there,
     * because that name is a shortened one too, and the undo of the first shortening, which gives the
     * long name back, takes the record away, so no later run treats the file as shortened.
     */
    public function testAnUndoHandsTheRecordOnAndTakesItAwayWithTheLongName(): void
    {
        $long = '/media/Film (2025)/Film The Room in the Tower (2025).mkv';
        $first = '/media/Film (2025)/Film The... (2025).mkv';
        $second = '/media/Film (2025)/Film... (2025).mkv';
        self::assertSucceeded($this->repository->record($first, $long, '2026-12-05 10:00:00'));
        self::assertSucceeded($this->repository->record($second, $first, '2026-12-05 11:00:00'));

        self::assertSucceeded($this->repository->putBack($second, $first));
        self::assertSame([$first => 'Film The Room in the Tower (2025).mkv'], self::assertSucceeded($this->repository->shortenedAmong([$first, $second])));

        self::assertSucceeded($this->repository->putBack($first, $long));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_shortened_names'));
        self::assertSucceeded($this->repository->putBack('/media/Film (2025)/Never Shortened.mkv', '/media/Film (2025)/Anything.mkv'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_shortened_names'));
    }

    /**
     * An undo that makes two shortened files trade names hands each record on to the path its own file takes, though
     * that path is the other file's now, and a file that gets its long name back has no record any more.
     */
    public function testAnUndoThatTradesNamesHandsEachRecordToItsOwnFile(): void
    {
        $one = '/media/Show (2024)/S01/Show - S01E01 - A....mkv';
        $two = '/media/Show (2024)/S01/Show - S01E01 - B....mkv';
        self::assertSucceeded($this->repository->record($one, '/media/Show (2024)/S01/Show - S01E01 - A Long Title.mkv', '2026-12-05 10:00:00'));
        self::assertSucceeded($this->repository->record($two, '/media/Show (2024)/S01/Show - S01E01 - B Long Title.mkv', '2026-12-05 10:00:00'));

        self::assertSame(2, self::assertSucceeded($this->repository->putBackTogether([$one => $two, $two => $one])));
        self::assertSame(
            [$one => 'Show - S01E01 - B Long Title.mkv', $two => 'Show - S01E01 - A Long Title.mkv'],
            self::assertSucceeded($this->repository->shortenedAmong([$one, $two])),
        );

        self::assertSucceeded($this->repository->putBackTogether([$two => '/media/Show (2024)/S01/Show - S01E01 - A Long Title.mkv', $one => $two]));
        self::assertSame([$two => 'Show - S01E01 - B Long Title.mkv'], self::assertSucceeded($this->repository->shortenedAmong([$one, $two, '/media/Show (2024)/S01/Show - S01E01 - A Long Title.mkv'])));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_shortened_names'));
    }
}
