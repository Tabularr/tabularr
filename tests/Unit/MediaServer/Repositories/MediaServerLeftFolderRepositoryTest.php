<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use App\MediaServer\Repositories\MediaServerLeftFolderRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The folders titles left whole wait for a read that sees a file there, each with the folder its title is in now. */
final class MediaServerLeftFolderRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private MediaServerLeftFolderRepository $left;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach (CurrentSchema::owedWorkStatements() as $sql) {
            $this->db->exec($sql);
        }
        $this->db->exec("CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT); INSERT INTO connections VALUES (4, 'plex'), (5, 'plex-2')");
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT); CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER);
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_extension TEXT, file_size INTEGER, edge_hash BLOB, deleted_at TEXT)');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->left = new MediaServerLeftFolderRepository($main, $logger, new SqliteRunnerFactory(), new OwedWorkLedger($main, $logger, new SqliteRunnerFactory()));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAFolderIsListedOnlyAfterAReadSawAFileThere(): void
    {
        self::assertTrue($this->left->record('plex', '/tv/Old', '/tv/New')->isSuccess());
        self::assertTrue($this->left->record('plex-2', '/tv/Old', '/tv/New')->isSuccess());
        self::assertSame(['/tv/Old'], $this->left->unseen(4)->getValue());
        self::assertSame([], $this->left->due()->getValue());

        self::assertTrue($this->left->noteListed(4, '/tv/Old')->isSuccess());
        self::assertSame([['connection' => 'plex', 'from' => '/tv/Old', 'to' => '/tv/New']], $this->left->due()->getValue());
        self::assertSame([[], ['/tv/Old']], [$this->left->unseen(4)->getValue(), $this->left->unseen(5)->getValue()]);

        self::assertTrue($this->left->wait('plex', '/tv/Old')->isSuccess());
        self::assertSame([[], ['/tv/Old']], [$this->left->due()->getValue(), $this->left->unseen(4)->getValue()]);
        self::assertTrue($this->left->forget('plex', '/tv/Old')->isSuccess());
        self::assertSame([], $this->left->unseen(4)->getValue());
    }

    /**
     * A folder {@see MediaServerLeftFolderRepository::askSoon()} set a time for is due a minute later with no
     * read of the server, then after twice the wait each time, and after the sixth ask it waits for a read.
     */
    public function testAFolderAskedAboutSoonIsDueAtGrowingWaitsAndThenWaitsForARead(): void
    {
        $at = static fn(int $minutes): string => DbClock::fromTimestamp((int) DbClock::parse('2026-01-01 00:00:00') + 60 * $minutes);
        self::assertTrue($this->left->record('plex', '/tv/Old', '/tv/New', $at(0))->isSuccess());
        self::assertTrue($this->left->record('plex', '/tv/One', '/tv/Two', $at(0))->isSuccess());
        self::assertTrue($this->left->askSoon('plex', '/tv/Old', $at(0))->isSuccess());
        $asks = [];
        for ($minute = 0; $minute <= 600; $minute++) {
            foreach ($this->left->due($at($minute))->getValue() as $folder) {
                $asks[] = [$minute, $folder['from']];
                self::assertTrue($this->left->askAgain('plex', $folder['from'], $at($minute))->isSuccess());
            }
        }
        self::assertSame([[1, '/tv/Old'], [3, '/tv/Old'], [7, '/tv/Old'], [15, '/tv/Old'], [31, '/tv/Old'], [63, '/tv/Old']], $asks);
        self::assertSame(['/tv/Old', '/tv/One'], $this->left->unseen(4)->getValue());

        self::assertTrue($this->left->record('plex', '/tv/Old', '/tv/New', $at(600))->isSuccess());
        self::assertTrue($this->left->askSoon('plex', '/tv/Old', $at(600))->isSuccess());
        self::assertTrue($this->left->askAgain('plex', '/tv/Old', $at(601))->isSuccess());
        self::assertSame([], $this->left->due($at(602))->getValue());
        self::assertCount(1, $this->left->due($at(603))->getValue(), 'A later rename starts the waits again.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function copies(): iterable
    {
        yield 'a video with the same edge hash and size in another title' => ["(9, 2, 'mkv', 500, x'aa', NULL)", true];
        yield 'the same in the title itself' => ["(9, 1, 'mp4', 500, x'aa', NULL)", true];
        yield 'another size' => ["(9, 2, 'mkv', 501, x'aa', NULL)", false];
        yield 'another edge hash' => ["(9, 2, 'mkv', 500, x'ab', NULL)", false];
        yield 'a copy that is deleted' => ["(9, 2, 'mkv', 500, x'aa', '2026-01-01 00:00:00')", false];
        yield 'an image with a copy' => ["(9, 2, 'jpg', 70, x'cc', NULL)", false];
        yield 'files with no edge hash' => ["(9, 2, 'mkv', 600, NULL, NULL)", false];
        yield 'empty files' => ["(9, 2, 'mkv', 0, x'ee', NULL)", false];
    }

    /** Tabularr's own file rows say whether a video of the moved title has an identical copy, at the folder it left and at the one it went to. */
    #[DataProvider('copies')]
    public function testACopiedVideoIsKnownFromTheFileRows(string $other, bool $expected): void
    {
        $this->db->exec("INSERT INTO media_titles VALUES (1, '/tv/New'), (2, '/tv/Else'); INSERT INTO media_items VALUES (1, 1), (2, 2);
            INSERT INTO media_files VALUES (1, 1, 'MKV', 500, x'aa', NULL), (2, 1, 'jpg', 70, x'cc', NULL), (3, 1, 'mkv', 600, NULL, NULL), (4, 1, 'mkv', 0, x'ee', NULL), " . $other);

        self::assertSame($expected, $this->left->holdsACopiedVideo('/tv/Old', '/tv/New')->getValue());
        self::assertSame($expected, $this->left->holdsACopiedVideo('/tv/New', '/tv/Newer')->getValue(), 'The row still names the folder it left.');
        self::assertFalse($this->left->holdsACopiedVideo('/tv/Old', '/tv/Nowhere')->getValue());
    }

    /** Both folders a title left in two renames point at where it is now, and one it came back to is left no more. */
    public function testALaterRenameMovesTheEarlierFoldersWithIt(): void
    {
        self::assertTrue($this->left->record('plex', '/tv/A', '/tv/B')->isSuccess());
        self::assertTrue($this->left->record('plex', '/tv/B', '/tv/C')->isSuccess());
        self::assertSame(['/tv/A' => '/tv/C', '/tv/B' => '/tv/C'], $this->rows());

        self::assertTrue($this->left->record('plex', '/tv/C', '/tv/A')->isSuccess());
        self::assertSame(['/tv/B' => '/tv/A', '/tv/C' => '/tv/A'], $this->rows());
    }

    public function testAFolderNoReadSawAFileAtIsForgottenInTime(): void
    {
        self::assertTrue($this->left->record('plex', '/tv/Old', '/tv/New', '2026-01-01 00:00:00')->isSuccess());
        self::assertTrue($this->left->record('plex', '/tv/One', '/tv/Two', DbClock::fromTimestamp((int) DbClock::parse('2026-01-01 00:00:00') + 86400 * SettingsRegistry::MEDIASERVER_LEFT_FOLDER_DAYS))->isSuccess());
        self::assertSame(['/tv/Old' => '/tv/New', '/tv/One' => '/tv/Two'], $this->rows());

        self::assertTrue($this->left->record('plex', '/tv/One', '/tv/Two', '2026-06-01 00:00:00')->isSuccess());
        self::assertSame(['/tv/One' => '/tv/Two'], $this->rows());
    }

    /** A rename of any server's title clears what is out of time, so a connection that was removed leaves nothing behind. */
    public function testAFolderOfARemovedConnectionIsForgottenInTimeToo(): void
    {
        self::assertTrue($this->left->record('removed', '/tv/Old', '/tv/New', '2026-01-01 00:00:00')->isSuccess());
        self::assertTrue($this->left->record('plex', '/tv/One', '/tv/Two', '2026-06-01 00:00:00')->isSuccess());

        self::assertSame(['/tv/One' => '/tv/Two'], $this->rows());
    }

    /** @return array<string, string> */
    private function rows(): array
    {
        $rows = [];
        $read = $this->db->query("SELECT subject_path, detail FROM scan_owed_work_items WHERE reason = 'left-folder' ORDER BY subject_path");
        self::assertNotFalse($read);
        while (is_array($row = $read->fetchArray(SQLITE3_ASSOC))) {
            $rows[RowCast::string($row['subject_path'] ?? null)] = RowCast::string($row['detail'] ?? null);
        }

        return $rows;
    }
}
