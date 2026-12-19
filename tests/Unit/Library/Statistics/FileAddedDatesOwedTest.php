<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Statistics\FileAddedDatesOwed;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A media server turned off or on, or deleted, owes its files a new File Added date, which the
 * run gives them a range of file ids at a time, going on from the place a stopped run reached and
 * starting again when the server is changed once more.
 *
 * Files 1, 7000, and 12000 lie in three ranges. Plex (1) dates each of them, and Jellyfin (2)
 * dates files 1 and 12000 earlier than Plex, and file 7000 alone, where Plex gives a placeholder.
 */
final class FileAddedDatesOwedTest extends LibraryMutationDatabaseTest
{
    /** @var list<string> */
    private array $lines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex'), (2, 'jellyfin', 'Jellyfin', 'jellyfin')");
        foreach ([1, 7000, 12000] as $id) {
            $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, '/m/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 0, 'now')");
        }
        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 1, 'plex', 'p1', '2025-01-01 00:00:00', 'now', 'now'),
            (2, 7000, 1, 'plex', 'p2', '0001-01-01 00:00:00', 'now', 'now'),
            (3, 12000, 1, 'plex', 'p3', '2025-02-01 00:00:00', 'now', 'now'),
            (4, 1, 2, 'jellyfin', 'j1', '2023-01-01 00:00:00', 'now', 'now'),
            (5, 7000, 2, 'jellyfin', 'j2', '2023-02-01 00:00:00', 'now', 'now'),
            (6, 12000, 2, 'jellyfin', 'j3', '2023-03-01 00:00:00', 'now', 'now')");
    }

    public function testAServerTurnedOffLeavesItsFilesDatedByTheServersInUse(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertNotSame($this->fresh(), $this->stored(), 'Until the run, the files keep the dates Jellyfin gave.');
        self::assertTrue($this->anyOwed());

        $dated = $this->repaid();

        self::assertSame(3, $dated, 'Files 1 and 12000 take the date of Plex, and file 7000 has none.');
        self::assertSame([1 => $this->epoch('2025-01-01'), 12000 => $this->epoch('2025-02-01')], $this->stored());
        self::assertSame($this->fresh(), $this->stored());
        self::assertFalse($this->anyOwed());
        self::assertSame(['The File Added date of 3 files changed after 1 media server connection was turned on or off, or deleted, and the run took 0.0 s.'], $this->lines);

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');
        self::assertSame(3, $this->repaid());
        self::assertSame($this->fresh(), $this->stored());
        self::assertSame([1 => $this->epoch('2023-01-01'), 7000 => $this->epoch('2023-02-01'), 12000 => $this->epoch('2023-03-01')], $this->stored());
    }

    public function testAStoppedRunGoesOnFromThePlaceItReached(): void
    {
        $this->exec("UPDATE connections SET deleted_at = 'now' WHERE id = 2");
        $batches = 0;
        $this->repaid(static function () use (&$batches): bool {
            $batches++;

            return false;
        });

        self::assertSame(1, $batches);
        self::assertSame([2 => SettingsRegistry::FILE_ADDED_DATES_IDS_PER_BATCH], $this->owed(), 'The place is the last file id of the first range.');
        self::assertSame($this->epoch('2025-01-01'), $this->stored()[1]);
        self::assertSame($this->epoch('2023-03-01'), $this->stored()[12000], 'A file past the place keeps its date until the run reaches it.');

        $calls = 0;
        $dated = $this->repaid(static function () use (&$calls): bool {
            $calls++;

            return true;
        });
        self::assertSame(2, $calls, 'The run goes on with the second and third ranges.');
        self::assertSame(2, $dated);
        self::assertSame([], $this->owed());
        self::assertSame($this->fresh(), $this->stored());
    }

    public function testAServerChangedAgainDuringTheRunStartsFromItsFirstFile(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $this->repaid(static fn(): bool => false);
        self::assertSame([2 => SettingsRegistry::FILE_ADDED_DATES_IDS_PER_BATCH], $this->owed());

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');
        self::assertSame([2 => 0], $this->owed());
        $this->repaid();

        self::assertSame($this->fresh(), $this->stored());
        self::assertSame($this->epoch('2023-01-01'), $this->stored()[1], 'File 1, which the stopped run had passed, is dated by Jellyfin again.');
    }

    public function testARunWithNothingOwedChangesNothingAndLogsNothing(): void
    {
        $before = $this->stored();

        self::assertSame(0, $this->repaid());
        self::assertSame($before, $this->stored());
        self::assertSame([], $this->lines);
    }

    /**
     * Runs the dating and returns how many file dates changed, after asserting it succeeded.
     *
     * @param (callable(int): bool)|null $onBatch
     */
    private function repaid(?callable $onBatch = null): int
    {
        $dated = $this->owedFiles()->repay($onBatch);
        self::assertTrue($dated->isSuccess(), $dated->getMessage());

        return $dated->getValue();
    }

    private function anyOwed(): bool
    {
        $owed = $this->owedFiles()->anyOwed();
        self::assertTrue($owed->isSuccess(), $owed->getMessage());

        return $owed->getValue();
    }

    private function owedFiles(): FileAddedDatesOwed
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $line): void {
            $this->lines[] = $line;
        });

        return new FileAddedDatesOwed($this->main, $this->factory, $logger, new SettableMonotonicClock(), new OwedWorkLedger($this->main, $logger, $this->factory));
    }

    /** @return array<int, int> */
    private function stored(): array
    {
        return $this->pairs('SELECT media_file_id, added_at FROM media_file_server_added_dates ORDER BY media_file_id');
    }

    /**
     * Each file's date worked out from the rows of the media servers in use, written out apart
     * from the app's own SQL.
     *
     * @return array<int, int>
     */
    private function fresh(): array
    {
        return $this->pairs("SELECT msf.media_file_id, MIN(CAST(strftime('%s', msf.remote_added_at) AS INTEGER)) FROM mediaserver_files msf
            JOIN connections c ON c.id = msf.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL
            WHERE msf.remote_added_at >= '1990-01-01' GROUP BY msf.media_file_id ORDER BY msf.media_file_id");
    }

    /** @return array<int, int> */
    private function owed(): array
    {
        return $this->pairs('SELECT connection_id, after_file_id FROM owed_file_dates ORDER BY connection_id');
    }

    /** @return array<int, int> */
    private function pairs(string $sql): array
    {
        $pairs = [];
        foreach ($this->rows($sql) as $row) {
            $values = array_values($row);
            $pairs[RowCast::int($values[0])] = RowCast::int($values[1]);
        }

        return $pairs;
    }

    private function epoch(string $date): int
    {
        return RowCast::int($this->db->querySingle("SELECT CAST(strftime('%s', '{$date}') AS INTEGER)"));
    }
}
