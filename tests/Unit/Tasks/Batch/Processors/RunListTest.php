<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Batch\Processors\RunList;
use PHPUnit\Framework\TestCase;

/**
 * The working table of a run writes its rows as it was given them, and keeps the statements that
 * write them, so a list of a million files is not slowed by preparing and binding each value.
 */
final class RunListTest extends TestCase
{
    private SqliteConnection $db;

    private RunList $list;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->list = new RunList($mainDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        self::assertTrue($this->list->open()->isSuccess());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheFoundFilesOfARunAreWrittenWithOneStatement(): void
    {
        $prepared = 0;
        $this->db->setAuthorizer(static function (int $action, mixed $table) use (&$prepared): int {
            if ($action === \SQLite3::INSERT && $table === 'run_found') {
                $prepared++;
            }

            return \SQLite3::OK;
        });
        for ($index = 0; $index < 1_500; $index++) {
            self::assertTrue($this->list->found(sprintf('/media/Shows/Title %04d/Episode.mkv', $index))->isSuccess());
        }
        self::assertTrue($this->list->scopeCount()->isSuccess());
        $this->db->setAuthorizer(null);

        self::assertSame(1, $prepared, 'Every few hundred files are written by the statement prepared for the first.');
        self::assertSame(1_500, $this->db->querySingle('SELECT count(*) FROM temp.run_found'));
    }

    /** The files of a group are read by their paths, in the list's order, and a path it does not list gives none. */
    public function testTheRowsOfSomePathsAreReadInTheListsOrder(): void
    {
        foreach (range(1, 700) as $index) {
            self::assertTrue($this->list->add(sprintf('/tv/%03d.mkv', $index), '/tv')->isSuccess());
        }
        self::assertTrue($this->list->seal()->isSuccess());

        $rows = $this->list->rowsOf(['/tv/690.mkv', '/tv/002.mkv', '/tv/none.mkv']);

        self::assertTrue($rows->isSuccess(), $rows->getMessage());
        self::assertSame(['/tv/002.mkv', '/tv/690.mkv'], array_column($rows->getValue(), 'path'));
    }

    public function testEveryPathIsListedAsItIsOnTheDiskInItsOrder(): void
    {
        $paths = [];
        for ($index = 0; $index < 1_200; $index++) {
            $paths[] = sprintf('/media/Shows/Title %04d/Épisode "%d".mkv', $index, $index);
        }
        // A Linux file name need not be valid UTF-8, and JSON cannot hold such a name.
        $paths[] = "/media/Shows/Title 0600/Caf\xE9.mkv";
        $paths[] = '/media/Shows/Title 0601/Tab' . "\t" . 'and \\ back.mkv';
        foreach (array_reverse($paths) as $path) {
            self::assertTrue($this->list->found($path)->isSuccess());
        }
        $listed = [];
        self::assertTrue($this->list->eachFoundInOrder(function (string $path) use (&$listed): bool {
            $listed[] = $path;

            return $this->list->add($path, dirname($path))->isSuccess();
        })->isSuccess());
        self::assertTrue($this->list->seal()->isSuccess());
        sort($paths, SORT_STRING);
        self::assertSame($paths, $listed);

        $read = $this->list->rowsAfter(0, 5_000);
        self::assertTrue($read->isSuccess());
        self::assertSame($paths, array_column($read->getValue(), 'path'));
        self::assertSame(array_map(dirname(...), $paths), array_column($read->getValue(), 'title'));
    }
}
