<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\Core\Database\Schema\RuntimeSchema;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The rows a scan records for the changed files a media server has not listed are written in
 * batches, each in one transaction. A scan of 10,600 changed files with three servers records
 * about 31,800 rows, and a commit for each row is what made the scan's check of the files the
 * servers do not list take 18.7 to 19.9 s on a lab guest.
 */
final class MediaServerOwedReadRepositoryRecordTest extends LibraryMutationDatabaseTest
{
    /** @var list<bool> whether a transaction was open as each row was written */
    private array $inTransaction = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->db->createFunction('noted_in_transaction', function (): int {
            $this->inTransaction[] = $this->db->inTransaction();

            return 1;
        }, 0);
        $this->exec('CREATE TEMP TRIGGER noted_owed_read AFTER INSERT ON main.scan_owed_work_items BEGIN SELECT noted_in_transaction(); END');
    }

    public function testTheTimedRowsAreWrittenInsideTransactions(): void
    {
        $repository = new MediaServerOwedReadRepository($this->main, $this->factory, $this->logger, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory));
        $files = array_map(static fn(int $id): array => ['media_file_id' => $id, 'title_path' => '/music/Album ' . intdiv($id, 10)], range(1, 1_200));

        $written = $repository->record(5, $files, '2026-12-05 12:00:00', '2026-12-05 12:05:00', false);

        self::assertSame(1_200, $written->getValue());
        self::assertSame(1_200, (int) $this->db->querySingle('SELECT COUNT(*) FROM owed_media_server_reads'));
        self::assertSame([true], array_values(array_unique($this->inTransaction)), 'Every row is written inside a transaction, not as a commit of its own.');
    }

    public function testTheRowsWaitingOnALibraryScanAreWrittenInsideTransactions(): void
    {
        $repository = new MediaServerOwedReadRepository($this->main, $this->factory, $this->logger, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory));
        $files = array_map(static fn(int $id): array => [
            'media_file_id'     => $id,
            'title_path'        => '/music/Album ' . intdiv($id, 10),
            'remote_library_id' => '7',
            'library_mark'      => 'mark',
            'scan_mark'         => 'scan',
            'first_fill'        => false,
        ], range(1, 1_200));

        $written = $repository->recordLibraryWaits(6, $files, '2026-12-05 12:00:00', false);

        self::assertSame(1_200, $written->getValue());
        self::assertSame([true], array_values(array_unique($this->inTransaction)), 'Every row is written inside a transaction, not as a commit of its own.');
    }

    public function testARowAlreadyRecordedKeepsItsReadsAndCountsAsUnchanged(): void
    {
        $repository = new MediaServerOwedReadRepository($this->main, $this->factory, $this->logger, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->exec("INSERT INTO owed_media_server_reads (connection_id, media_file_id, title_path, owed_at, reads, next_read_at) VALUES (5, 1, '/music/Album 0', '2026-12-04 00:00:00', 2, '2026-12-04 00:05:00')");

        $written = $repository->record(5, [['media_file_id' => 1, 'title_path' => '/music/Album 0'], ['media_file_id' => 2, 'title_path' => '/music/Album 0']], '2026-12-05 12:00:00', '2026-12-05 12:05:00', false);

        self::assertSame(1, $written->getValue());
        self::assertSame(2, (int) $this->db->querySingle('SELECT reads FROM owed_media_server_reads WHERE media_file_id = 1'));
    }
}
