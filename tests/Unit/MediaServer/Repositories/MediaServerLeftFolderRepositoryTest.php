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
        self::assertSame([], $this->left->listed()->getValue());

        self::assertTrue($this->left->noteListed(4, '/tv/Old')->isSuccess());
        self::assertSame([['connection' => 'plex', 'from' => '/tv/Old', 'to' => '/tv/New']], $this->left->listed()->getValue());
        self::assertSame([[], ['/tv/Old']], [$this->left->unseen(4)->getValue(), $this->left->unseen(5)->getValue()]);

        self::assertTrue($this->left->wait('plex', '/tv/Old')->isSuccess());
        self::assertSame([[], ['/tv/Old']], [$this->left->listed()->getValue(), $this->left->unseen(4)->getValue()]);
        self::assertTrue($this->left->forget('plex', '/tv/Old')->isSuccess());
        self::assertSame([], $this->left->unseen(4)->getValue());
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
